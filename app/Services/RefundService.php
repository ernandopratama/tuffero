<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\RefundItem;
use App\Models\RefundReturn;
use App\Models\Setting;
use App\Models\SupportChat;
use App\Models\User;
use App\Notifications\StaffEvent;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Refund barang bermasalah (D-043, D-044, D-246) dan retur produk utuh (D-097, dibuka lagi D-270). Sistem tidak pernah menyetujui apa pun otomatis dan
 * tidak memindahkan uang: transfer manual di luar sistem (D-031), nomor rekening tidak disimpan. Foto dan video
 * bukti diunggah di form (disk privat, D-244) atau dikirim ke WhatsApp atau email admin.
 *
 * Alur: submitted (CS menghubungi pelanggan) -> awaiting_evidence (CS memeriksa video) -> under_review (Admin Toko memutuskan, D-239)
 * -> approved (CS mencatat transfer) -> refunded. Ditolak atau dibatalkan dari tahap mana pun sebelum disetujui; pengajuan dengan
 * pengiriman balik (RefundReturnService) juga bisa ditolak setelah disetujui selama dananya belum dikembalikan.
 * Dana atau pengganti baru boleh diberikan setelah barang diterima dan sesuai, kecuali barang kurang atau dikecualikan Admin Toko (D-270).
 */
class RefundService
{
    /** Bawaan bila setting belum ada: retur 3 hari kalender (D-097), klaim 168 jam (D-043), proses sampai dana diterima 7 hari (D-043). */
    private const DEFAULT_RETURN_DAYS = 3;

    private const DEFAULT_CLAIM_HOURS = 168;

    private const DEFAULT_PAYOUT_DAYS = 7;

    /** Bukti per pengajuan (D-244): foto disimpan ulang sebagai WebP, video disimpan apa adanya. */
    public const EVIDENCE_MAX_FILES = 5;

    public const EVIDENCE_TYPES = ['image/jpeg' => 'webp', 'image/png' => 'webp', 'video/mp4' => 'mp4', 'video/quicktime' => 'mov'];

    /** Bukti dihapus sekian hari setelah pengajuan selesai, ditolak, atau dibatalkan (D-244). */
    public const EVIDENCE_KEEP_DAYS = 75;

    private const EVIDENCE_MAX_BYTES = 90 * 1024 * 1024;

    public function __construct(private StaffNotifier $notifier, private CustomerBlockService $blocks, private CustomerNotifier $customers, private RefundReturnService $returns, private ImageService $images, private PaymentRefundService $payments) {}

    // ---------- pelanggan ----------

    /**
     * Verifikasi kepemilikan lewat nomor pesanan dan email atau HP, lalu kembalikan yang boleh diajukan. Pesan galat sama untuk
     * pesanan yang tidak ada dan data yang tidak cocok (anti-enumerasi).
     *
     * @return array<string, mixed>
     */
    public function lookup(string $orderNumber, string $contact): array
    {
        $order = Order::findForContact($orderNumber, $contact);

        if (! $order) {
            throw ValidationException::withMessages(['order' => 'not_found']);
        }

        return $this->summary($order);
    }

    /**
     * @param  array{order_number: string, contact: string, reason_type: string, customer_choice: string, packing_ack?: ?bool, description: string, contact_preference: string, items: list<array{id: int, quantity: int}>}  $data
     * @return array{refund: Refund, created: bool}
     */
    public function submit(array $data, string $idempotencyKey, ?string $ip, ?string $userAgent): array
    {
        if (! in_array($data['customer_choice'], Refund::CHOICES_BY_REASON[$data['reason_type']] ?? [], true)) {
            throw ValidationException::withMessages(['customer_choice' => 'choice_required']);
        }

        // Makanan rusak yang dikirim balik harus dibungkus rapat; pelanggan menyatakan paham lewat pop-up di form (D-246).
        if (in_array($data['reason_type'], Refund::PACKING_REASONS, true) && $this->returns->requires($data['reason_type']) && empty($data['packing_ack'])) {
            throw ValidationException::withMessages(['packing_ack' => 'packing_required']);
        }

        // Tarif kurir diambil sebelum transaksi supaya kunci pesanan tidak menunggu Biteship.
        $return = $this->returns->requires($data['reason_type']) && ! Refund::where('idempotency_key', $idempotencyKey)->exists()
            ? $this->returnFor($data, fn (Order $order, int $weight, int $value) => $this->returns->quote($order, $data['reason_type'], $weight, $value, $data))
            : null;

        return DB::transaction(function () use ($data, $idempotencyKey, $ip, $userAgent, $return) {
            $found = Order::findForContact($data['order_number'], $data['contact']);

            if (! $found) {
                throw ValidationException::withMessages(['order' => 'not_found']);
            }

            // Kunci pesanan: dua pengajuan bersamaan untuk barang yang sama diproses bergiliran, jadi jumlah tidak melebihi pesanan.
            $order = Order::whereKey($found->id)->lockForUpdate()->firstOrFail();

            if ($existing = Refund::where('idempotency_key', $idempotencyKey)->first()) {
                if ($existing->order_id !== $order->id) {
                    throw ValidationException::withMessages(['order' => 'not_found']);
                }

                return ['refund' => $existing, 'created' => false];
            }

            // Form hanya terbuka setelah CS mengizinkan (D-293); batas klaim dihitung sampai pelanggan meminta di chat atau melapor.
            $complaint = $this->permission($order);

            if ($problem = $this->problem($order, $data['reason_type'], $complaint->reported_at)) {
                throw ValidationException::withMessages(['order' => $problem]);
            }

            $lines = $this->lines($order, $data['items']);

            $refund = Refund::create([
                'public_ref' => (string) str()->uuid(),
                'refund_number' => $this->number(),
                'order_id' => $order->id,
                'complaint_id' => $complaint->id,
                'idempotency_key' => $idempotencyKey,
                'requester_email' => $order->customer_email,
                'requester_phone' => $order->customer_phone,
                'contact_preference' => $data['contact_preference'],
                'reason_type' => $data['reason_type'],
                'customer_choice' => $data['customer_choice'],
                'goods_back_required' => in_array($data['reason_type'], Refund::SEND_BACK_REASONS, true),
                'description' => $data['description'],
                'requested_amount' => array_sum(array_column($lines, 'line_amount')),
                'evidence_status' => 'awaiting',
                'terms_version' => (string) (Setting::where('key', 'refund.terms_version')->value('value') ?: 'draf'),
                'terms_accepted_at' => now(),
                'status' => Refund::SUBMITTED,
                'due_at' => now()->addDays(self::payoutDays()),
                'ip_address' => $ip,
                'user_agent' => $userAgent ? mb_substr($userAgent, 0, 255) : null,
            ]);

            $refund->items()->createMany($lines);

            if ($return) {
                $refund->returnShipment()->create($return);
            }

            $this->history($refund, null, Refund::SUBMITTED, 'customer', null, null);
            $this->notify(['customer-service', 'store-admin', 'owner', 'super-admin'], 'refund_submitted', $refund, 'Pengajuan '.($refund->customer_choice === 'refund' ? 'refund' : 'retur')." {$refund->refund_number} menunggu diproses", $this->reasonLabel($refund->reason_type));
            $this->customers->refund($refund, 'submitted');

            return ['refund' => $refund, 'created' => true];
        }, 3);
    }

    /** Batas satu berkas bukti: 90 MB (di bawah batas 100 MB server), atau batas PHP bila lebih kecil. */
    public static function evidenceMaxBytes(): int
    {
        return (int) min(self::EVIDENCE_MAX_BYTES, UploadedFile::getMaxFilesize());
    }

    /** Menambah satu foto atau video bukti selama CS belum menyatakan buktinya lengkap. */
    public function addEvidence(Refund $refund, UploadedFile $file): Refund
    {
        $extension = self::EVIDENCE_TYPES[(string) $file->getMimeType()] ?? throw ValidationException::withMessages(['file' => 'evidence_type']);
        $path = 'refund-evidence/'.bin2hex(random_bytes(20)).'.'.$extension;

        $stored = $extension === 'webp'
            ? Storage::disk('local')->put($path, $this->images->toWebp($file))
            : Storage::disk('local')->putFileAs(dirname($path), $file, basename($path));

        if (! $stored) {
            throw new \RuntimeException('Bukti refund gagal disimpan.');
        }

        try {
            return DB::transaction(function () use ($refund, $path, $extension, $file) {
                $locked = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
                $files = $locked->evidence_files ?? [];

                if (! in_array($locked->status, [Refund::SUBMITTED, Refund::AWAITING_EVIDENCE], true)) {
                    throw ValidationException::withMessages(['file' => 'evidence_closed']);
                }

                if (count($files) >= self::EVIDENCE_MAX_FILES) {
                    throw ValidationException::withMessages(['file' => 'evidence_max']);
                }

                $locked->forceFill(['evidence_files' => [...$files, ['path' => $path, 'mime' => $extension === 'webp' ? 'image/webp' : (string) $file->getMimeType()]]])->save();

                return $locked;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }
    }

    /** Tugas harian: hapus bukti pengajuan yang sudah tertutup lewat masa simpan, dihitung dari perubahan terakhirnya. */
    public function pruneEvidence(): int
    {
        return Refund::whereNotNull('evidence_files')
            ->whereIn('status', [Refund::REFUNDED, Refund::REJECTED, Refund::CANCELLED])
            ->where('updated_at', '<', now()->subDays(self::EVIDENCE_KEEP_DAYS))
            ->get()->each(fn (Refund $refund) => $this->forgetEvidence($refund))->count();
    }

    /** Hapus semua berkas bukti (masa simpan habis atau permintaan hapus data); berkasnya dihapus setelah commit. */
    public function forgetEvidence(Refund $refund): void
    {
        $paths = array_column($refund->evidence_files ?? [], 'path');
        $refund->forceFill(['evidence_files' => null])->save();
        DB::afterCommit(fn () => rescue(fn () => Storage::disk('local')->delete($paths), report: false));
    }

    /**
     * Perkiraan dana kembali untuk barang yang dipilih, sebelum pengajuan dibuat (D-280). Hanya dibaca; tidak memanggil Biteship atau Midtrans.
     *
     * @param  array{order_number: string, contact: string, reason_type: string, items: list<array{id: int, quantity: int}>}  $data
     * @return array{items: int, shipping: int, total: int, method: string|null}
     */
    public function estimate(array $data): array
    {
        return $this->returnFor($data, fn (Order $order, int $weight, int $value) => $this->estimated($order, $this->draft($order, $value)));
    }

    /** Refund yang belum disimpan, supaya perkiraan memakai rumus yang sama dengan persetujuan (`shippingShare` dan `totalRefund`). */
    private function draft(Order $order, int $value): Refund
    {
        $draft = (new Refund(['customer_choice' => 'refund', 'requested_amount' => $value, 'return_fee' => 0]))->setRelation('order', $order);

        return $draft->forceFill(['shipping_amount' => $this->shippingShare($draft, $value)]);
    }

    /** @return array{items: int, shipping: int, total: int, method: string|null} `method` null = transfer manual ke rekening pemesan */
    private function estimated(Order $order, Refund $draft): array
    {
        return ['items' => $draft->requested_amount, 'shipping' => $draft->shipping_amount, 'total' => $draft->totalRefund(), 'method' => $this->payments->methodFor($order)];
    }

    /**
     * Pilihan kurir pengembalian untuk barang dan masalah yang dipilih (D-239), dengan perkiraan dana setelah ongkirnya dipotong
     * (`total` per kurir) bila ongkir itu ditanggung pelanggan.
     *
     * @param  array{order_number: string, contact: string, reason_type: string, items: list<array{id: int, quantity: int}>}  $data
     * @return array{payer: string, value: int, rates: list<array<string, mixed>>, estimate: array{items: int, shipping: int, total: int, method: string|null}}
     */
    public function returnRates(array $data): array
    {
        if (! $this->returns->requires($data['reason_type'])) {
            throw ValidationException::withMessages(['return' => 'return_not_needed']);
        }

        return $this->returnFor($data, function (Order $order, int $weight, int $value) use ($data) {
            $quote = $this->returns->rates($order, $data['reason_type'], $weight, $value);
            $draft = $this->draft($order, $value);
            $estimate = $this->estimated($order, $draft);
            $quote['rates'] = array_map(
                fn (array $rate) => $rate + ['total' => $draft->forceFill(['return_fee' => $quote['payer'] === 'customer' ? $rate['fee'] : 0])->totalRefund()],
                $quote['rates'],
            );

            return $quote + ['estimate' => $estimate];
        });
    }

    /**
     * Memeriksa pemilik, batas waktu, dan barang, lalu menghitung berat dan nilainya dari database.
     *
     * @param  array<string, mixed>  $data
     *
     * @template T of array
     *
     * @param  callable(Order, int, int): T  $use
     * @return T
     */
    private function returnFor(array $data, callable $use): array
    {
        $order = Order::findForContact($data['order_number'], $data['contact']);

        if (! $order) {
            throw ValidationException::withMessages(['order' => 'not_found']);
        }

        if ($problem = $this->problem($order, $data['reason_type'], $this->permission($order)->reported_at)) {
            throw ValidationException::withMessages(['order' => $problem]);
        }

        $lines = $this->lines($order, $data['items']);
        $weights = $order->items()->pluck('weight_gram_snapshot', 'id');
        $weight = array_sum(array_map(fn (array $line) => (int) $weights[$line['order_item_id']] * $line['quantity'], $lines));

        return $use($order, max(1, $weight), array_sum(array_column($lines, 'line_amount')));
    }

    // ---------- admin ----------

    /** CS sudah menghubungi pelanggan (untuk retur ini adalah konfirmasi yang diwajibkan D-097) dan menunggu video. */
    public function contacted(Refund $refund, ?string $note, User $actor): Refund
    {
        return $this->step($refund, [Refund::SUBMITTED], function (Refund $locked) use ($note, $actor) {
            $locked->forceFill(['status' => Refund::AWAITING_EVIDENCE, 'contacted_at' => now(), 'admin_note' => $note ?: $locked->admin_note])->save();
            $this->history($locked, Refund::SUBMITTED, Refund::AWAITING_EVIDENCE, 'admin', $actor->id, $note);
        });
    }

    /**
     * Hasil pemeriksaan video unboxing. Lengkap: lanjut ke Admin Toko. Kurang lengkap: tetap menunggu, catatan menjelaskan kekurangannya.
     * Video yang dikirim lewat WhatsApp atau email tidak disimpan di sistem.
     */
    public function recordEvidence(Refund $refund, string $result, string $channel, string $note, User $actor): Refund
    {
        return $this->step($refund, [Refund::SUBMITTED, Refund::AWAITING_EVIDENCE], function (Refund $locked) use ($result, $channel, $note, $actor) {
            $complete = $result === 'received';
            $from = $locked->status;
            $to = $complete ? Refund::UNDER_REVIEW : Refund::AWAITING_EVIDENCE;

            $locked->forceFill([
                'status' => $to,
                'evidence_status' => $complete ? 'received' : 'insufficient',
                'evidence_channel' => $channel,
                'evidence_received_at' => $complete ? now() : $locked->evidence_received_at,
                'evidence_note' => $note,
                'contacted_at' => $locked->contacted_at ?? now(),
            ])->save();

            $this->history($locked, $from, $to, 'admin', $actor->id, ($complete ? 'Video lengkap. ' : 'Video kurang lengkap. ').$note);

            if ($complete && $locked->decisionProblem() === null) {
                $this->notify(['store-admin'], 'refund_review', $locked, ($locked->customer_choice === 'refund' ? 'Refund' : 'Retur')." {$locked->refund_number} menunggu keputusan Anda", $this->reasonLabel($locked->reason_type));
            } elseif (! $complete) {
                // Catatan staf tidak ikut dikirim; pelanggan hanya diminta melengkapi video. Bisa berulang, jadi kuncinya bernomor urut.
                $this->customers->refund($locked, 'evidence_insufficient', $locked->order->histories()->where('refund_id', $locked->id)->count());
            }
        });
    }

    /**
     * Admin Toko menyetujui dengan nilai yang boleh lebih kecil dari yang diminta (alasannya wajib), tidak pernah lebih besar. `$amount` adalah
     * nilai barang, atau total dana bila `$isTotal`. Bagian ongkir awal ditambahkan server (D-270), kecuali `$withShipping` dilepas (D-289). Ongkir retur yang ditanggung pelanggan dipotong di sini (D-239); resinya dibuat sesudahnya
     * lewat RefundReturnService::issue.
     */
    public function approve(Refund $refund, int $amount, ?string $note, User $actor, bool $withShipping = true, bool $isTotal = false): Refund
    {
        return $this->step($refund, [Refund::UNDER_REVIEW], function (Refund $locked) use ($amount, $note, $actor, $withShipping, $isTotal) {
            if ($locked->evidence_status !== 'received') {
                throw ValidationException::withMessages(['refund' => 'Video unboxing belum dinyatakan lengkap.']);
            }

            if ($problem = $locked->decisionProblem()) {
                throw ValidationException::withMessages(['refund' => $problem]);
            }

            // Kunci pesanan: dua persetujuan bersamaan untuk pesanan yang sama tidak mengembalikan ongkir melebihi yang dibayar.
            Order::whereKey($locked->order_id)->lockForUpdate()->firstOrFail();

            $return = $locked->needsGoodsBack() ? ($locked->returnShipment ?? $this->returns->expectSelfSent($locked)) : null;
            ['goods' => $goods, 'shipping' => $shipping, 'return_fee' => $returnFee, 'total' => $total] = $this->decision($locked, $amount, $withShipping, $isTotal);
            $full = $this->breakdown($locked, $locked->requested_amount);

            if ($total < $full['total'] && blank($note)) {
                throw ValidationException::withMessages(['note' => 'Tulis alasan dana lebih kecil dari yang diminta atau ongkir tidak dikembalikan.']);
            }

            $withheld = ! $withShipping && $full['shipping'] > 0;

            $locked->forceFill(['status' => Refund::APPROVED, 'approved_amount' => $goods, 'shipping_amount' => $shipping, 'return_fee' => $returnFee, 'decided_by_user_id' => $actor->id, 'decided_at' => now(), 'admin_note' => $note ?: $locked->admin_note])->save();
            $this->history($locked, Refund::UNDER_REVIEW, Refund::APPROVED, 'admin', $actor->id, trim(($shipping ? 'Termasuk ongkir Rp'.number_format($shipping, 0, ',', '.').'. ' : '').($withheld ? 'Ongkir kirim tidak dikembalikan. ' : '').($note ?? '')));
            AuditLog::record('refund.approved', $locked, ['refund' => $locked->refund_number, 'requested' => $locked->requested_amount, 'approved' => $goods, 'shipping' => $shipping, 'shipping_withheld' => $withheld, 'return_fee' => $returnFee, 'note' => $note], $actor->id);

            if (! $return || $return->isGood()) {
                // Tanpa barang yang ditunggu, atau barangnya sudah diperiksa lebih dulu karena resinya otomatis (D-294).
                $this->announceApproved($locked);
            } else {
                // CS dikabari lagi setelah barang diperiksa. Batas proses sementara; dihitung ulang penuh saat barang diterima (D-239).
                $return->forceFill(['send_by' => now()->addDays(RefundReturnService::SEND_DAYS)])->save();
                $locked->forceFill(['due_at' => now()->addDays(RefundReturnService::SEND_DAYS + self::payoutDays())])->save();

                // Dengan resi Tuffero, pelanggan dikabari saat resinya ada.
                if ($return->status === RefundReturn::SELF_SENT) {
                    $this->notify(['customer-service'], 'refund_approved', $locked, "Pengajuan {$locked->refund_number} disetujui, barang harus dikirim balik", 'Hubungi pelanggan untuk alamat gudang dan cara kirim');
                    $this->customers->refund($locked, 'send_back');
                }
            }

            // D-122: retur produk utuh yang disetujui bisa melengkapi hitungan berturut-turut dan memblokir pembelian baru.
            $this->blocks->evaluate($locked);
        });
    }

    /**
     * D-270: Admin Toko mengecualikan kirim balik untuk makanan rusak, basi, atau masalah lain yang tidak praktis dikirim. Bukti harus sudah
     * lengkap dan alasannya wajib. Bila sudah disetujui, dana atau penggantinya langsung bisa diselesaikan CS; resi yang belum diambil dibatalkan.
     */
    public function waiveGoods(Refund $refund, string $note, User $actor): Refund
    {
        return $this->step($refund, [Refund::UNDER_REVIEW, Refund::APPROVED], function (Refund $locked) use ($note, $actor) {
            if (! $locked->canWaiveGoods()) {
                throw ValidationException::withMessages(['refund' => 'Kirim balik tidak bisa dikecualikan untuk pengajuan ini.']);
            }

            $this->returns->close($locked, 'Barang tidak perlu dikirim balik');
            $locked->forceFill(['goods_waived_at' => now(), 'goods_waived_by_user_id' => $actor->id, 'goods_waived_note' => mb_substr($note, 0, 255)])->save();
            $this->history($locked, $locked->status, $locked->status, 'admin', $actor->id, 'Dikecualikan dari kirim balik. '.$note);
            AuditLog::record('refund.goods_waived', $locked, ['refund' => $locked->refund_number, 'reason' => $locked->reason_type, 'note' => $note], $actor->id);

            if ($locked->status === Refund::APPROVED) {
                $locked->forceFill(['due_at' => now()->addDays(self::payoutDays())])->save();
                $this->announceApproved($locked);
            }
        });
    }

    /** Disetujui dan tidak menunggu barang: CS menyelesaikan, pelanggan dikabari. */
    private function announceApproved(Refund $locked): void
    {
        $locked->customer_choice === 'refund'
            ? $this->notify(['customer-service'], 'refund_approved', $locked, "Refund {$locked->refund_number} disetujui, dana menunggu dikembalikan", $this->payments->methodFor($locked->order)
                ? 'Buka rincian refund, lalu tekan Kembalikan lewat Midtrans'
                : 'Hubungi pelanggan untuk data rekening, lalu transfer manual')
            : $this->notify(['customer-service'], 'refund_approved', $locked, "Retur {$locked->refund_number} disetujui, {$locked->outcomeLabel()} menunggu diberikan", 'Hubungi pelanggan, lalu catat nomor resi atau kode voucher di rincian pengajuan');
        $this->customers->refund($locked, 'approved');
    }

    /**
     * CS mencatat pilihan pelanggan setelah video dinyatakan lengkap: dana kembali, kirim ulang, atau voucher pengganti. Pelanggan yang
     * memilih; Admin Toko tetap memutuskan. Ongkir hanya untuk pengembalian dana, jadi tidak bisa diganti bila ongkir sudah ikut disetujui.
     */
    public function choose(Refund $refund, string $choice, ?string $note, User $actor): Refund
    {
        // D-249: pilihan menentukan menu (Refund atau Retur & Tukar) dan terkunci setelah Admin Toko memutuskan.
        return $this->step($refund, [Refund::UNDER_REVIEW], function (Refund $locked) use ($choice, $note, $actor) {
            $locked->forceFill(['customer_choice' => $choice, 'admin_note' => $note ?: $locked->admin_note])->save();
            $this->history($locked, $locked->status, $locked->status, 'admin', $actor->id, trim('Pilihan pelanggan: '.['refund' => 'dana dikembalikan', 'resend' => 'kirim ulang', 'voucher' => 'voucher'][$choice].'. '.($note ?? '')));
        });
    }

    public function reject(Refund $refund, string $reason, User $actor): Refund
    {
        return $this->step($refund, $this->closable($refund), function (Refund $locked) use ($reason, $actor) {
            $from = $locked->status;
            $this->returns->close($locked, 'Pengajuan retur ditolak');
            $locked->forceFill(['status' => Refund::REJECTED, 'rejection_reason' => $reason, 'decided_by_user_id' => $actor->id, 'decided_at' => now()])->save();
            $this->history($locked, $from, Refund::REJECTED, 'admin', $actor->id, $reason);
            AuditLog::record('refund.rejected', $locked, ['refund' => $locked->refund_number, 'reason' => $reason], $actor->id);
            // Alasan yang ditulis staf tidak ikut dikirim (bisa berisi catatan internal).
            $this->customers->refund($locked, 'rejected');
        });
    }

    /** Dibatalkan oleh CS, misalnya pelanggan menarik pengajuan. Barang yang tadinya diklaim bebas lagi. */
    public function cancel(Refund $refund, string $note, User $actor): Refund
    {
        return $this->step($refund, $this->closable($refund), function (Refund $locked) use ($note, $actor) {
            $from = $locked->status;

            if ($locked->returnShipment?->received_at) {
                throw ValidationException::withMessages(['refund' => 'Barang retur sudah diterima gudang. Minta Admin Toko memutuskan.']);
            }

            $this->returns->close($locked, 'Pengajuan retur dibatalkan');
            $locked->forceFill(['status' => Refund::CANCELLED, 'admin_note' => $note])->save();
            $this->history($locked, $from, Refund::CANCELLED, 'admin', $actor->id, $note);
        });
    }

    /**
     * Dana sudah dikembalikan lewat transfer manual (D-031). Yang dicatat hanya referensi transfer, bukan nomor rekening.
     * Status pesanan tidak diubah: refund ini per barang dan bisa sebagian, berbeda dari pembatalan pesanan.
     */
    public function markRefunded(Refund $refund, string $reference, ?string $note, User $actor): Refund
    {
        return $this->step($refund, [Refund::APPROVED], function (Refund $locked) use ($reference, $note, $actor) {
            if ($problem = $locked->goodsBackProblem()) {
                throw ValidationException::withMessages(['refund' => $problem]);
            }

            $locked->forceFill([
                'status' => Refund::REFUNDED, 'refund_method' => ['refund' => 'manual_transfer', 'resend' => 'resend', 'voucher' => 'voucher'][$locked->customer_choice] ?? 'manual_transfer', 'refund_reference' => $reference,
                'refunded_at' => now(), 'refunded_by_user_id' => $actor->id, 'admin_note' => $note ?: $locked->admin_note,
            ])->save();
            $this->history($locked, Refund::APPROVED, Refund::REFUNDED, 'admin', $actor->id, trim("Referensi: {$reference}. ".($note ?? '')));
            AuditLog::record('refund.completed', $locked, ['refund' => $locked->refund_number, 'method' => $locked->refund_method, 'amount' => $locked->customer_choice === 'refund' ? $locked->totalRefund() : 0], $actor->id);
            $this->customers->refund($locked, 'refunded');
        });
    }

    // ---------- aturan ----------

    /** Batas hari sampai dana diterima pelanggan (D-043). */
    public static function payoutDays(): int
    {
        return (int) (Setting::where('key', 'refund.payout_days_max')->value('value') ?: self::DEFAULT_PAYOUT_DAYS);
    }

    /**
     * Tahap yang masih bisa ditolak atau dibatalkan. Yang sudah disetujui hanya bila ada pengiriman balik: dananya belum keluar.
     *
     * @return list<string>
     */
    private function closable(Refund $refund): array
    {
        return $refund->returnShipment()->exists() ? [...Refund::OPEN, Refund::APPROVED] : Refund::OPEN;
    }

    /**
     * Kapan barang diterima: dari tracking Biteship (delivered_at), atau saat pesanan ditandai selesai bila tidak ada.
     */
    public function receivedAt(Order $order): ?CarbonImmutable
    {
        if ($order->status !== Order::COMPLETED) {
            return null;
        }

        $at = data_get($order, 'shipment.delivered_at')
            ?? $order->histories()->where('status_type', 'order')->where('to_status', Order::COMPLETED)->latest('id')->value('created_at')
            ?? $order->updated_at;

        return $at ? CarbonImmutable::parse($at) : null;
    }

    /** Batas akhir pengajuan untuk jenis masalah ini: retur produk utuh 3 hari kalender (D-097), klaim lainnya 168 jam (D-043). */
    public function deadline(CarbonImmutable $receivedAt, string $reason): CarbonImmutable
    {
        return $reason === Refund::RETURN_REASON
            ? $receivedAt->addDays((int) (Setting::where('key', 'refund.return_window_days')->value('value') ?: self::DEFAULT_RETURN_DAYS))
            : $receivedAt->addHours((int) (Setting::where('key', 'refund.claim_window_hours')->value('value') ?: self::DEFAULT_CLAIM_HOURS));
    }

    /**
     * Bagian ongkir awal yang ikut dikembalikan (D-270): ongkir yang dibayar pelanggan (tanpa subsidi gratis ongkir, D-126) sebanding nilai
     * barang yang disetujui terhadap seluruh barang di pesanan, dibulatkan ke bawah. Hanya untuk dana kembali, dan jumlah semua pengajuan
     * tidak melebihi ongkir yang dibayar. Panggil dengan baris pesanan terkunci bila hasilnya disimpan.
     */
    public function shippingShare(Refund $refund, int $amount): int
    {
        return $this->shippingRule($refund)($amount);
    }

    /** @return \Closure(int): int bagian ongkir untuk sebuah nilai barang; data pesanan dibaca sekali supaya bisa dihitung berulang */
    private function shippingRule(Refund $refund): \Closure
    {
        $order = $refund->order;
        $paid = (int) $order->shipping_fee - (int) $order->shipping_discount;
        $goods = (int) $order->items()->sum('line_total') - (int) $order->discount_total;

        if ($refund->customer_choice !== 'refund' || $paid < 1 || $goods < 1) {
            return fn (int $amount) => 0;
        }

        $returned = (int) Refund::where('order_id', $order->id)->whereKeyNot($refund->id)->whereIn('status', Refund::CLAIMING)->sum('shipping_amount');

        return fn (int $amount) => max(0, min(intdiv($paid * min($amount, $goods), $goods), $paid - $returned));
    }

    /**
     * Rincian dana bila `$amount` disetujui. Dipakai persetujuan dan perkiraan di layar, supaya angka yang tampil sama dengan yang disimpan.
     * Dengan `$isTotal`, `$amount` adalah total akhir dan dibagi ke barang dan ongkir sebanding (D-289).
     *
     * @return array{goods: int, shipping: int, return_fee: int, total: int}
     */
    public function breakdown(Refund $refund, int $amount, bool $withShipping = true, bool $isTotal = false): array
    {
        $return = $refund->needsGoodsBack() ? $refund->returnShipment : null;
        $returnFee = $return?->payer === 'customer' ? (int) $return->fee : 0;
        $share = $withShipping ? $this->shippingRule($refund) : fn (int $goods) => 0;

        if (! $isTotal) {
            $shipping = $share($amount);

            return ['goods' => $amount, 'shipping' => $shipping, 'return_fee' => $returnFee, 'total' => $amount + $shipping - $returnFee];
        }

        // Nilai barang terkecil yang bersama ongkirnya mencapai total; ongkir mengisi sisanya, jadi tidak pernah melebihi bagian D-270.
        $gross = $amount + $returnFee;
        [$goods, $high] = [1, max(1, $gross)];

        while ($goods < $high) {
            $middle = intdiv($goods + $high, 2);
            $middle + $share($middle) >= $gross ? $high = $middle : $goods = $middle + 1;
        }

        return ['goods' => $goods, 'shipping' => max(0, $gross - $goods), 'return_fee' => $returnFee, 'total' => $amount];
    }

    /**
     * Rincian dana yang boleh disetujui Admin Toko, atau galat bila di luar batas.
     *
     * @return array{goods: int, shipping: int, return_fee: int, total: int}
     */
    public function decision(Refund $refund, int $amount, bool $withShipping, bool $isTotal): array
    {
        $field = $isTotal ? 'total_amount' : 'approved_amount';
        $most = $this->breakdown($refund, $refund->requested_amount, $withShipping)[$isTotal ? 'total' : 'goods'];

        if ($amount < 1 || $amount > $most) {
            throw ValidationException::withMessages([$field => ($isTotal ? 'Total dana' : 'Nilai disetujui').' harus antara Rp1 dan Rp'.number_format($most, 0, ',', '.').'.']);
        }

        $result = $this->breakdown($refund, $amount, $withShipping, $isTotal);

        if ($result['goods'] <= $result['return_fee']) {
            throw ValidationException::withMessages([$field => 'Nilai barang yang disetujui harus lebih besar dari ongkir retur Rp'.number_format($result['return_fee'], 0, ',', '.').' yang dipotong.']);
        }

        return $result;
    }

    /** Izin CS yang masih berlaku untuk pesanan ini (D-293); tanpa itu pengajuan ditolak. */
    private function permission(Order $order): Complaint
    {
        $complaint = Complaint::active()->where('order_id', $order->id)->where('status', Complaint::OPENED)->first();

        return $complaint ?? throw ValidationException::withMessages(['order' => 'permission_required']);
    }

    /**
     * Izin CS yang berjalan (`opened`), atau permintaan yang masih menunggu CS (`waiting`) dari chat maupun laporan lama. `at` = saat
     * pelanggan meminta.
     *
     * @return array{status: 'opened'|'waiting', at: CarbonInterface}|null
     */
    private function request(Order $order): ?array
    {
        if ($complaint = Complaint::active()->where('order_id', $order->id)->first()) {
            return ['status' => $complaint->status === Complaint::OPENED ? 'opened' : 'waiting', 'at' => $complaint->reported_at];
        }

        $chat = SupportChat::where('order_id', $order->id)->where('status', SupportChat::OPEN)->whereNotNull('refund_requested_at')->oldest('refund_requested_at')->first();

        return $chat ? ['status' => 'waiting', 'at' => $chat->refund_requested_at] : null;
    }

    /** Kode alasan pengajuan tidak bisa dibuat, atau null bila boleh. `$at` = saat pelanggan meminta di chat, atau melapor bila dicatat CS. */
    public function problem(Order $order, string $reason, CarbonInterface $at): ?string
    {
        $received = $this->receivedAt($order);

        if (! $received) {
            return 'not_received';
        }

        return $this->deadline($received, $reason)->lt($at) ? 'window_closed' : null;
    }

    /**
     * Tombol Retur / Refund di Pesanan Saya (D-250, D-293): `open` bisa minta ke CS lewat chat, `waiting` menunggu CS, `opened` form sudah diizinkan CS,
     * `claimed` semua barang sudah diajukan (yang ditolak atau dibatalkan tidak dihitung), `closed` batas klaim lewat, null pesanan belum selesai.
     * `$at` = saat pelanggan meminta, bila permintaannya belum tercatat.
     */
    public function requestState(Order $order, ?CarbonInterface $at = null): ?string
    {
        $received = $this->receivedAt($order);

        if (! $received) {
            return null;
        }

        if (! $this->hasClaimableItems($order)) {
            return 'claimed';
        }

        $request = $this->request($order);

        return $this->problem($order, 'damaged', $request['at'] ?? $at ?? now()) ? 'closed' : ($request['status'] ?? 'open');
    }

    /** Masih ada barang yang belum diajukan. */
    public function hasClaimableItems(Order $order): bool
    {
        $claimed = $this->claimed($order);

        return $order->items->contains(fn (OrderItem $item) => $item->quantity > ($claimed[$item->id] ?? 0));
    }

    /** @return array<string, mixed> */
    private function summary(Order $order): array
    {
        $order->loadMissing('items', 'shipment');
        $received = $this->receivedAt($order);
        $claimed = $this->claimed($order);
        $discounts = $this->allocatedDiscounts($order);
        $request = $this->request($order);
        $at = $request['at'] ?? now();

        return [
            // `opened` = CS mengizinkan dan form bisa diisi (D-293); `waiting` atau null: halaman form mengarahkan ke chat.
            'request' => $request['status'] ?? null,
            'order_number' => $order->order_number,
            'has_discount' => $order->discount_total > 0,
            // Jenis masalah yang barangnya dikirim balik memakai resi dari Tuffero (D-239); kosong selama saklarnya mati.
            'return_reasons' => $this->returns->enabled() ? array_values(array_intersect(Refund::NEW_REASONS, array_keys(RefundReturnService::PAYERS))) : [],
            'pickup' => $this->returns->enabled() ? Order::addressLine($order->shipping_address) : null,
            // Jenis yang bisa diajukan dan penyelesaian yang ditawarkan per jenis (D-246).
            'reasons' => Refund::NEW_REASONS,
            'choices' => Refund::CHOICES_BY_REASON,
            'packing_reasons' => Refund::PACKING_REASONS,
            'received_at' => $received?->toIso8601String(),
            // Barang bermasalah 7 hari (D-043); retur produk utuh 3 hari kalender (D-097, D-270).
            'windows' => $received ? ['claim' => $this->window($received, 'damaged', $at), 'return' => $this->window($received, Refund::RETURN_REASON, $at)] : null,
            'send_back_reasons' => Refund::SEND_BACK_REASONS,
            'items' => $this->numbered($order)->map(fn ($item, int $number) => [
                // Nomor baris dalam pesanan ini, bukan ID database (rute publik).
                'id' => $number,
                'name' => $item->product_name_snapshot,
                'variant' => $item->variant_name_snapshot,
                'photo' => ($path = $item->variant?->product?->images->first()?->path) ? '/storage/'.$path : null,
                'unit_price' => $item->unit_price,
                // Yang dibayar untuk seluruh baris ini setelah bagian potongan voucher; nilai refund = lantai(paid_total x jumlah / dipesan).
                'paid_total' => $item->line_total - ($discounts[$item->id] ?? 0),
                'ordered' => $item->quantity,
                'available' => max(0, $item->quantity - ($claimed[$item->id] ?? 0)),
            ])->values()->all(),
        ];
    }

    /**
     * Item pesanan dengan kunci nomor baris 1, 2, 3 (urut ID). Item pesanan tidak pernah ditambah atau dihapus setelah
     * pesanan dibuat, jadi nomornya tetap antara cek pesanan dan pengajuan.
     *
     * @return Collection<int, OrderItem>
     */
    private function numbered(Order $order): Collection
    {
        return $order->items()->with('variant.product.images')->orderBy('id')->get()->values()->mapWithKeys(fn (OrderItem $item, int $index) => [$index + 1 => $item]);
    }

    /** @return array{open: bool, closes_at: string} */
    private function window(CarbonImmutable $received, string $reason, CarbonInterface $at): array
    {
        $closes = $this->deadline($received, $reason);

        return ['open' => $closes->gte($at), 'closes_at' => $closes->toIso8601String()];
    }

    /**
     * Jumlah barang yang sedang atau sudah diklaim per item pesanan (yang ditolak atau dibatalkan tidak dihitung).
     *
     * @return array<int, int>
     */
    private function claimed(Order $order): array
    {
        return RefundItem::query()
            ->join('refunds', 'refunds.id', '=', 'refund_items.refund_id')
            ->where('refunds.order_id', $order->id)
            ->whereIn('refunds.status', Refund::CLAIMING)
            ->groupBy('refund_items.order_item_id')
            ->selectRaw('refund_items.order_item_id as item_id, SUM(refund_items.quantity) as total')
            ->pluck('total', 'item_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Baris refund dari pesanan: harga dan jumlah diambil dari database, bukan dari browser.
     *
     * @param  list<array{id: int, quantity: int}>  $requested
     * @return list<array{order_item_id: int, quantity: int, unit_price_snapshot: int, line_amount: int}>
     */
    private function lines(Order $order, array $requested): array
    {
        $items = $this->numbered($order);
        $claimed = $this->claimed($order);
        $discounts = $this->allocatedDiscounts($order);
        $lines = [];

        foreach ($requested as $row) {
            $item = $items->get((int) $row['id']);
            $quantity = (int) $row['quantity'];

            if (! $item || isset($lines[$item->id])) {
                throw ValidationException::withMessages(['items' => 'items_invalid']);
            }

            if ($quantity < 1 || $quantity > $item->quantity - ($claimed[$item->id] ?? 0)) {
                throw ValidationException::withMessages(['items' => 'quantity_exceeded']);
            }

            $lines[$item->id] = [
                'order_item_id' => $item->id,
                'quantity' => $quantity,
                'unit_price_snapshot' => $item->unit_price,
                'line_amount' => $this->paidFor($item, $quantity, $discounts[$item->id] ?? 0),
            ];
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'items_invalid']);
        }

        return array_values($lines);
    }

    /**
     * Yang dibayar pelanggan untuk `$quantity` unit sebuah baris: harga baris dikurangi bagian potongan voucher, dibagi rata per unit
     * (dibulatkan ke bawah). Seluruh unit memberi persis yang dibayar; tidak pernah kurang dari Rp1 dan tidak lebih dari harga normal.
     */
    private function paidFor(OrderItem $item, int $quantity, int $discount): int
    {
        return max(1, intdiv(($item->line_total - $discount) * $quantity, $item->quantity));
    }

    /**
     * Potongan voucher pesanan (discount_total) dibagi ke tiap baris menurut besar barisnya; sisa pembulatan ke baris terakhir supaya
     * jumlahnya persis. Potongan produk dan kampanye sudah ada di harga satuan pesanan, jadi tidak dibagi lagi.
     *
     * @return array<int, int> id baris pesanan => potongan
     */
    private function allocatedDiscounts(Order $order): array
    {
        $items = $order->items()->orderBy('id')->get();
        $discount = (int) $order->discount_total;
        $base = (int) $items->sum('line_total');

        if ($discount <= 0 || $base <= 0) {
            return [];
        }

        $allocated = [];
        $left = $discount;

        foreach ($items as $i => $item) {
            $share = $i === $items->count() - 1 ? $left : intdiv($discount * $item->line_total, $base);
            $allocated[$item->id] = $share;
            $left -= $share;
        }

        return $allocated;
    }

    /**
     * @param  list<string>  $expected
     * @param  callable(Refund): void  $action
     */
    private function step(Refund $refund, array $expected, callable $action): Refund
    {
        return DB::transaction(function () use ($refund, $expected, $action) {
            $locked = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, $expected, true)) {
                throw ValidationException::withMessages(['refund' => 'Status pengajuan sudah berubah. Muat ulang halaman.']);
            }

            $action($locked);

            return $locked;
        }, 3);
    }

    private function history(Refund $refund, ?string $from, string $to, string $source, ?int $actorId, ?string $reason): void
    {
        $refund->logHistory($from, $to, $source, $actorId, $reason);
    }

    /** @param list<string> $roles */
    private function notify(array $roles, string $event, Refund $refund, string $title, string $excerpt): void
    {
        $this->notifier->toRoles($roles, new StaffEvent($event, 'refund', $refund->refund_number, $title, $excerpt));
    }

    private function reasonLabel(string $reason): string
    {
        return [
            'damaged' => 'Barang rusak', 'wrong_item' => 'Salah kirim', 'missing_item' => 'Barang kurang',
            'not_fit_for_consumption' => 'Tidak layak konsumsi', 'return_unopened' => 'Retur produk utuh', 'other' => 'Lainnya',
        ][$reason] ?? $reason;
    }

    private function number(): string
    {
        do {
            $number = 'RF'.now()->format('ym').'-'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while (Refund::where('refund_number', $number)->exists());

        return $number;
    }
}
