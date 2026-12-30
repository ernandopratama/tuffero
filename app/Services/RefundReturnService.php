<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Refund;
use App\Models\RefundReturn;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\StaffEvent;
use App\Services\Shipping\BiteshipShipmentService;
use App\Services\Shipping\ShippingProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Pengiriman balik barang retur (D-239). Pelanggan memilih kurir saat mengajukan; resi Biteship baru dibuat setelah ACC Admin Toko,
 * dijemput kurir di alamat kirim pesanan dan dikirim ke gudang pesanan. Dana baru boleh ditandai kembali setelah barang diperiksa.
 *
 * - Retur produk utuh: ongkir retur ditanggung pelanggan (dipotong dari dana refund).
 * - Salah kirim, rusak, tidak layak konsumsi, dan lainnya: ditanggung Tuffero (D-246, D-270). Barang kurang tanpa pengiriman balik.
 * - Saklar `refund.return_label_enabled` mati = tanpa resi Tuffero: pelanggan mengirim sendiri (`self_sent`), tetapi barang tetap harus
 *   diterima dan diperiksa. Pengajuan yang sudah memilih kurir tetap memakai resi walau saklar dimatikan.
 * - Barang rusak, salah kirim, dan tidak layak konsumsi sampai `refund.auto_label_max`: resi terbit otomatis setelah bukti pertama
 *   terkirim, tanpa menunggu ACC, karena CS sudah menyaring lewat chat (D-294). Dananya tetap diputuskan setelah barang diperiksa.
 * - Barang wajib dikirim dalam SEND_DAYS hari sejak disetujui (D-270); lihat closeOverdue.
 */
class RefundReturnService
{
    /**
     * Jenis masalah yang barangnya dikirim balik => penanggung ongkir (D-239, D-246, D-270). Isinya sama dengan Refund::SEND_BACK_REASONS.
     */
    public const PAYERS = [Refund::RETURN_REASON => 'customer', 'wrong_item' => 'store', 'damaged' => 'store', 'not_fit_for_consumption' => 'store', 'other' => 'store'];

    /** Jenis masalah yang resinya boleh terbit otomatis (D-294); lainnya dan retur produk utuh tetap menunggu Admin Toko. */
    public const AUTO_REASONS = ['wrong_item', 'damaged', 'not_fit_for_consumption'];

    /** Resi yang belum diambil kurir setelah sekian hari dibatalkan otomatis. */
    public const LABEL_DAYS = 3;

    /** Batas mengirim barang sejak disetujui, dan berapa hari sebelumnya pelanggan diingatkan (D-270). */
    public const SEND_DAYS = 7;

    public const REMIND_DAYS = 2;

    public function __construct(private ShippingProvider $shipping, private BiteshipShipmentService $biteship, private StaffNotifier $notifier, private CustomerNotifier $customers) {}

    public function enabled(): bool
    {
        return Setting::where('key', 'refund.return_label_enabled')->value('value') === '1';
    }

    public function requires(string $reason): bool
    {
        return isset(self::PAYERS[$reason]) && $this->enabled();
    }

    // ---------- pelanggan ----------

    /**
     * Layanan termurah tiap ekspedisi dari alamat kirim pesanan ke gudang, termurah dulu (D-284). Ongkir yang ditanggung pelanggan
     * harus lebih kecil dari nilai barang.
     *
     * @return array{payer: string, value: int, rates: list<array<string, mixed>>}
     */
    public function rates(Order $order, string $reason, int $weightGram, int $value): array
    {
        $payer = self::PAYERS[$reason];

        return [
            'payer' => $payer,
            'value' => $value,
            'rates' => collect($this->shipping->rates($order->shipping_address, $weightGram, toWarehouse: true))
                ->sortBy('fee')->unique('courier')->values()
                ->map(fn (array $rate) => $rate + ['allowed' => $payer === 'store' || $rate['fee'] < $value, 'nearby_url' => $this->nearbyUrl($rate, $order->shipping_address)])
                ->all(),
        ];
    }

    /**
     * Pencarian Google Maps cabang ekspedisi di sekitar pelanggan (D-284): Biteship tidak memberi lokasi cabang. Hanya kecamatan dan kota,
     * tanpa nama jalan, supaya alamat pelanggan tidak ikut terkirim ke Google.
     *
     * @param  array<string, mixed>  $rate
     * @param  array<string, mixed>  $address
     */
    private function nearbyUrl(array $rate, array $address): string
    {
        $name = ['jnt' => 'J&T Express', 'sicepat' => 'SiCepat Ekspres'][$rate['courier']] ?? $rate['courier_name'];
        $area = implode(', ', array_filter([$address['district'] ?? null, $address['city'] ?? null]));

        return 'https://www.google.com/maps/search/?'.http_build_query(['api' => 1, 'query' => trim("{$name} {$area}")]);
    }

    /**
     * Tarif dihitung ulang server untuk kurir pilihan; nominal yang dilihat pelanggan harus sama dengan yang dicatat.
     *
     * @param  array{return_courier?: ?string, return_service?: ?string, return_fee?: ?int}  $choice
     * @return array{courier_code: string, service_code: string, courier_label: string, fee: int, payer: string, weight_gram: int, pickup_address: array<string, mixed>|null} kolom refund_returns tanpa refund_id
     */
    public function quote(Order $order, string $reason, int $weightGram, int $value, array $choice): array
    {
        if (blank($choice['return_courier'] ?? null) || blank($choice['return_service'] ?? null)) {
            throw ValidationException::withMessages(['return' => 'return_courier_required']);
        }

        $quote = $this->rates($order, $reason, $weightGram, $value);
        $rate = collect($quote['rates'])->first(fn (array $rate) => $rate['courier'] === $choice['return_courier'] && $rate['service'] === $choice['return_service']);

        if (! $rate) {
            throw ValidationException::withMessages(['return' => 'return_courier_required']);
        }

        if (! $rate['allowed']) {
            throw ValidationException::withMessages(['return' => 'return_fee_too_high']);
        }

        if ($quote['payer'] === 'customer' && (int) ($choice['return_fee'] ?? -1) !== $rate['fee']) {
            throw ValidationException::withMessages(['return' => 'return_fee_changed']);
        }

        return [
            'courier_code' => $rate['courier'], 'service_code' => $rate['service'], 'courier_label' => mb_substr($rate['label'], 0, 100),
            'fee' => $rate['fee'], 'payer' => $quote['payer'], 'weight_gram' => $weightGram, 'pickup_address' => $order->shipping_address,
        ];
    }

    /** Disetujui saat saklar resi mati: barang tetap ditunggu dan diperiksa gudang, tanpa kurir dan ongkir yang tercatat (D-270). */
    public function expectSelfSent(Refund $locked): RefundReturn
    {
        $return = $locked->returnShipment()->create([
            'courier_code' => 'self', 'service_code' => 'self', 'courier_label' => 'Dikirim sendiri oleh pelanggan', 'fee' => 0,
            'payer' => self::PAYERS[$locked->reason_type] ?? 'store', 'weight_gram' => 0, 'pickup_address' => $locked->order->shipping_address, 'status' => RefundReturn::SELF_SENT,
        ]);
        $locked->setRelation('returnShipment', $return);

        return $return;
    }

    // ---------- resi ----------

    /**
     * D-294: resi langsung terbit saat pengajuan dikirim. Biteship yang gagal tidak menggagalkan pengajuan: resinya dibuat saat disetujui
     * Admin Toko seperti biasa. Hanya dicoba sekali, supaya jawaban Biteship yang hilang di jalan tidak menghasilkan dua order kurir.
     */
    public function issueAutomatically(Refund $refund): bool
    {
        if (! $this->automatic($refund)) {
            return false;
        }

        try {
            $this->issue($refund, null);

            return true;
        } catch (ValidationException $e) {
            Log::warning('Automatic return label failed', ['refund' => $refund->refund_number, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Batasnya dihitung dari semua pengajuan pesanan ini, supaya pesanan besar tidak bisa dipecah menjadi beberapa pengajuan kecil. */
    private function automatic(Refund $refund): bool
    {
        return $refund->isOpen() && $refund->goods_waived_at === null && in_array($refund->reason_type, self::AUTO_REASONS, true) && $this->enabled()
            && $refund->returnShipment()->where('status', RefundReturn::PENDING)->whereNull('issued_at')->exists()
            && (int) Refund::where('order_id', $refund->order_id)->whereIn('status', Refund::CLAIMING)->sum('requested_amount') <= (int) Setting::where('key', 'refund.auto_label_max')->value('value');
    }

    /**
     * Menerbitkan resi di Biteship setelah ACC, atau otomatis saat diajukan (`$actor` null, D-294). Kunci baris refund: klik ganda tidak
     * membuat dua order kurir.
     */
    public function issue(Refund $refund, ?User $actor): RefundReturn
    {
        // Tanpa pengulangan transaksi: di dalamnya ada panggilan ke Biteship.
        return DB::transaction(function () use ($refund, $actor) {
            [$locked, $return] = $this->lock($refund);

            $allowed = $actor === null ? $this->automatic($locked) : $locked->sendingBack();

            if (! $allowed || $return->received_at !== null || ! in_array($return->status, RefundReturn::ISSUABLE, true)) {
                throw ValidationException::withMessages(['refund' => 'Resi retur tidak bisa dibuat pada tahap ini. Muat ulang halaman.']);
            }

            $result = $this->biteship->createReturnOrder($return, $locked);

            $return->forceFill([
                'status' => $result['status'], 'provider_order_id' => $result['provider_order_id'], 'waybill_id' => $result['waybill_id'],
                'routing_code' => $result['routing_code'], 'issued_at' => now(), 'expires_at' => now()->addDays(self::LABEL_DAYS),
                // Resi yang baru terbit mendekati batas tetap bisa dipakai penuh.
                'send_by' => $actor === null ? now()->addDays(self::SEND_DAYS) : $return->send_by?->max(now()->addDays(self::LABEL_DAYS)),
            ])->save();

            if ($actor === null) {
                // Sama seperti saat disetujui: batas proses sementara, dihitung ulang saat barang diterima.
                $locked->forceFill(['due_at' => now()->addDays(self::SEND_DAYS + RefundService::payoutDays())])->save();
            }

            $locked->logHistory($locked->status, $locked->status, $actor ? 'admin' : 'system', $actor?->id, 'Resi retur dibuat '.($actor ? '' : 'otomatis saat diajukan ')."({$return->courier_label}).");
            $this->announce($locked, $return);

            return $return;
        });
    }

    /**
     * Pengajuan yang sudah disetujui ditolak atau dibatalkan. Dipanggil di dalam transaksi dengan baris refund terkunci. Resi yang belum
     * diambil kurir dibatalkan; paket di perjalanan harus ditunggu sampai diterima gudang supaya barang pelanggan tidak menggantung.
     */
    public function close(Refund $locked, string $reason): void
    {
        $return = $locked->returnShipment()->lockForUpdate()->first();

        if (! $return || $return->received_at !== null || in_array($return->status, [...RefundReturn::ISSUABLE, RefundReturn::SELF_SENT], true)) {
            return;
        }

        if (! in_array($return->status, RefundReturn::WAITING_PICKUP, true)) {
            throw ValidationException::withMessages(['refund' => 'Barang retur sedang dikirim ke gudang. Tunggu sampai diterima dan diperiksa.']);
        }

        $this->biteship->cancelReturnOrder($return, $reason);
        $this->retire($return, 'cancelled');
    }

    /** Dipanggil terjadwal: resi yang melewati batas dan belum diambil kurir dibatalkan. Admin Toko bisa menerbitkan resi baru. */
    public function expireDue(): int
    {
        $count = 0;

        foreach (RefundReturn::whereIn('status', RefundReturn::WAITING_PICKUP)->where('expires_at', '<', now())->whereNull('received_at')->with('refund')->get() as $due) {
            try {
                DB::transaction(function () use ($due) {
                    [$locked, $return] = $this->lock($due->refund);

                    if (! in_array($return->status, RefundReturn::WAITING_PICKUP, true) || $return->received_at !== null || $return->expires_at->isFuture()) {
                        return;
                    }

                    $this->biteship->cancelReturnOrder($return, 'Resi retur tidak dipakai');
                    $this->retire($return, RefundReturn::EXPIRED);
                    $locked->logHistory($locked->status, $locked->status, 'system', null, 'Resi retur kedaluwarsa karena paket belum diambil kurir.');
                    $this->notify(['store-admin', 'customer-service'], 'refund_return_problem', $locked, "Resi retur {$locked->refund_number} kedaluwarsa, paket belum diambil kurir");
                });
                $count++;
            } catch (ValidationException $e) {
                // Biteship menolak (biasanya kurir sudah mengambil): webhook yang memperbarui statusnya. Dicoba lagi di jadwal berikutnya.
                Log::info('Return label not expired', ['return' => $due->id, 'error' => $e->getMessage()]);
            }
        }

        return $count;
    }

    /**
     * Terjadwal setelah expireDue (D-270): mengingatkan pelanggan REMIND_DAYS hari sebelum batas kirim, lalu mengabari staf bila batasnya
     * lewat. Tidak ada pembatalan otomatis (D-278): kurir yang tidak datang bukan salah pelanggan, jadi Admin Toko yang memutuskan.
     *
     * @return array{reminded: int, flagged: int}
     */
    public function closeOverdue(): array
    {
        $count = ['reminded' => 0, 'flagged' => 0];
        $due = RefundReturn::whereNull('received_at')->where('send_by', '<', now()->addDays(self::REMIND_DAYS))
            ->whereIn('status', [...RefundReturn::ISSUABLE, ...RefundReturn::WAITING_PICKUP, RefundReturn::SELF_SENT])
            ->whereHas('refund', fn ($refund) => $refund->returning())->with('refund')->get();

        foreach ($due as $row) {
            $done = DB::transaction(function () use ($row) {
                [$locked, $return] = $this->lock($row->refund);

                if (! $locked->sendingBack() || $return->received_at !== null || $return->send_by === null) {
                    return null;
                }

                if ($return->send_by->isFuture()) {
                    // Belum ada resi yang bisa dipakai karena Biteship atau kurir: mengingatkan pelanggan tidak berguna.
                    if ($return->reminded_at !== null || ! in_array($return->status, [RefundReturn::EXPIRED, RefundReturn::SELF_SENT, ...RefundReturn::WAITING_PICKUP], true)) {
                        return null;
                    }

                    $return->forceFill(['reminded_at' => now()])->save();
                    $this->customers->refund($locked, 'send_reminder');

                    return 'reminded';
                }

                // Paket masih menunggu kurir: expireDue yang menutup resinya lebih dulu.
                if (in_array($return->status, RefundReturn::WAITING_PICKUP, true)) {
                    return null;
                }

                // Batasnya dilepas supaya staf dikabari sekali; keputusan selanjutnya di tangan Admin Toko.
                $return->forceFill(['send_by' => null])->save();
                $this->notify(['store-admin', 'customer-service'], 'refund_return_problem', $locked, "Batas kirim barang retur {$locked->refund_number} lewat, perlu keputusan");

                return 'flagged';
            }, 3);

            if ($done) {
                $count[$done]++;
            }
        }

        return $count;
    }

    /** Pembaruan dari webhook Biteship; event ganda tidak mengubah apa pun. */
    public function applyCarrierUpdate(RefundReturn $return, ?string $status, ?string $waybill): void
    {
        DB::transaction(function () use ($return, $status, $waybill) {
            $providerId = $return->provider_order_id;
            [$locked, $return] = $this->lock($return->refund);

            // Resi sudah diganti, dibatalkan, atau kedaluwarsa di antara pencarian dan kunci baris.
            if ($return->provider_order_id !== $providerId) {
                return;
            }

            if ($waybill) {
                $return->waybill_id = $waybill;
            }

            if ($status && $status !== $return->status && $return->status !== 'delivered') {
                $return->status = $status;

                if ($status === 'delivered') {
                    $this->notify(['warehouse', 'store-admin'], 'refund_return_arrived', $locked, "Barang retur {$locked->refund_number} tiba, perlu diperiksa", 'refund_return');
                } elseif (in_array($status, ['rejected', 'cancelled', 'courier_not_found', 'on_hold', 'returned', 'disposed'], true)) {
                    $this->notify(['store-admin', 'customer-service'], 'refund_return_problem', $locked, "Pengiriman retur {$locked->refund_number} bermasalah ({$status})");
                }
            }

            if (in_array($return->status, RefundReturn::ISSUABLE, true)) {
                $this->retire($return, $return->status);
            } else {
                $return->save();
            }

            $this->announce($locked, $return);
        }, 3);
    }

    // ---------- gudang ----------

    /**
     * Gudang atau Admin Toko memeriksa barang. Sesuai: batas proses dana dihitung ulang dari sekarang dan CS boleh menyelesaikan.
     * Bermasalah: dana tetap terkunci; pemutus refund menolak pengajuan, atau menandai ulang sebagai sesuai.
     */
    public function receive(Refund $refund, string $condition, ?string $note, User $actor): Refund
    {
        return DB::transaction(function () use ($refund, $condition, $note, $actor) {
            [$locked, $return] = $this->lock($refund);

            $recheck = $return->received_condition === 'problem' && $condition === 'good' && $actor->can('refunds.decide');

            if (! $locked->sendingBack() || ($return->received_at !== null && ! $recheck)) {
                throw ValidationException::withMessages(['refund' => 'Barang retur ini sudah diperiksa atau pengajuannya sudah ditutup. Muat ulang halaman.']);
            }

            $return->forceFill(['received_at' => $return->received_at ?? now(), 'received_condition' => $condition, 'received_note' => $note, 'received_by_user_id' => $actor->id])->save();
            $locked->logHistory($locked->status, $locked->status, 'admin', $actor->id, trim(($condition === 'good' ? 'Barang retur diterima dan sesuai. ' : 'Barang retur bermasalah. ').($note ?? '')));

            AuditLog::record('refund.goods_checked', $locked, ['refund' => $locked->refund_number, 'condition' => $condition], $actor->id);

            if ($condition === 'good') {
                $locked->forceFill(['due_at' => now()->addDays(RefundService::payoutDays())])->save();
                $locked->isOpen()
                    ? $this->notify(['store-admin', 'customer-service'], 'refund_review', $locked, "Barang retur {$locked->refund_number} sudah diperiksa dan sesuai, ".($locked->status === Refund::UNDER_REVIEW ? 'menunggu keputusan Admin Toko' : 'menunggu bukti diperiksa CS'))
                    : $this->notify(['customer-service'], 'refund_approved', $locked, "Barang retur {$locked->refund_number} sudah diperiksa, {$locked->outcomeLabel()} siap ".($locked->customer_choice === 'refund' ? 'dikembalikan' : 'diberikan'));
            } else {
                $this->notify(['store-admin', 'customer-service'], 'refund_return_problem', $locked, "Barang retur {$locked->refund_number} bermasalah, perlu keputusan Admin Toko");
            }

            return $locked;
        }, 3);
    }

    // ---------- bantuan ----------

    /** @return array{0: Refund, 1: RefundReturn} */
    private function lock(Refund $refund): array
    {
        $locked = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
        $return = $locked->returnShipment()->lockForUpdate()->first();

        if (! $return) {
            throw ValidationException::withMessages(['refund' => 'Pengajuan ini tidak memakai pengiriman balik.']);
        }

        $locked->setRelation('returnShipment', $return);

        return [$locked, $return];
    }

    /** Resi tidak berlaku lagi: nomor lama dilepas dan penerbitan berikutnya memakai nomor rujukan baru. */
    private function retire(RefundReturn $return, string $status): void
    {
        $return->forceFill(['status' => $status, 'provider_order_id' => null, 'waybill_id' => null, 'routing_code' => null, 'expires_at' => null, 'attempt' => $return->attempt + 1])->save();
    }

    /** Kabar ke pelanggan begitu nomor resi ada (sering baru lewat webhook); sekali per penerbitan. */
    private function announce(Refund $refund, RefundReturn $return): void
    {
        if ($return->labelReady() && in_array($return->status, RefundReturn::WAITING_PICKUP, true)) {
            $this->customers->refund($refund, 'return_label', $return->attempt);
        }
    }

    /** @param list<string> $roles */
    private function notify(array $roles, string $event, Refund $refund, string $title, string $kind = 'refund'): void
    {
        $this->notifier->toRoles($roles, new StaffEvent($event, $kind, $refund->refund_number, $title, 'Pesanan '.$refund->order->order_number));
    }
}
