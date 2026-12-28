<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderCancellationRequest as CancellationRequest;
use App\Models\PaymentEvent;
use App\Models\Refund;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\StaffEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Refund otomatis lewat Midtrans untuk pembatalan pesanan terbayar yang sudah di-ACC Admin Toko (D-138 tahap 4). Bawaan MATI
 * (`cancellation.auto_refund_enabled`): dinyalakan setelah akun produksi Midtrans, aktivasi refund, dan saldo terverifikasi.
 * Hanya kartu, QRIS, GoPay, dan ShopeePay; virtual account tidak punya refund di Midtrans, jadi tetap manual (`CancellationService::markRefunded`).
 * Jumlah selalu total pesanan dari database, tidak pernah dari browser.
 */
class PaymentRefundService
{
    /** Metode bayar yang punya Refund API Midtrans dan aktif di Tuffero. */
    private const AUTO_TYPES = ['credit_card', 'qris', 'gopay', 'shopeepay'];

    public function __construct(private MidtransService $midtrans, private StaffNotifier $notifier, private CustomerNotifier $customers) {}

    public static function enabled(): bool
    {
        return (string) (Setting::where('key', 'cancellation.auto_refund_enabled')->value('value') ?? '0') === '1';
    }

    /** Event bayar terakhir yang melunasi pesanan (settlement atau capture). */
    private function paidEvent(Order $order): ?PaymentEvent
    {
        return PaymentEvent::where('order_id', $order->id)->whereIn('transaction_status', ['settlement', 'capture'])->latest('id')->first();
    }

    /** Pesanan ini bisa direfund otomatis: metode bayarnya didukung dan Midtrans terkonfigurasi. */
    public function eligible(Order $order): bool
    {
        $type = $this->paidEvent($order)?->payment_type;

        return $type !== null && in_array($type, self::AUTO_TYPES, true) && $this->midtrans->enabled();
    }

    /** Tombol "Coba refund otomatis" tampil: pengajuan disetujui, dana menunggu, fitur menyala, dan metode didukung. */
    public function available(CancellationRequest $request, Order $order): bool
    {
        return self::enabled() && $request->status === CancellationRequest::APPROVED && $order->payment_status === 'refund_pending' && $this->eligible($order);
    }

    /**
     * Mencoba mengembalikan dana lewat Midtrans. Kunci baris pesanan dan pengajuan menahan klik ganda dan ACC bersamaan; `refund_key` =
     * nomor pengajuan membuat percobaan ulang aman di sisi Midtrans. Tidak ada percobaan ulang di latar belakang (staf bisa
     * mentransfer manual sementara itu): hanya percobaan pertama setelah ACC dan tombol eksplisit.
     *
     * @return string `skipped` (tidak berlaku), `done`, atau `failed`
     */
    public function attempt(CancellationRequest $request, ?User $actor = null): string
    {
        return DB::transaction(function () use ($request, $actor) {
            $order = Order::whereKey($request->order_id)->lockForUpdate()->firstOrFail();
            $locked = CancellationRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if (! $this->available($locked, $order)) {
                return 'skipped';
            }

            $event = $this->paidEvent($order);
            $void = $event->payment_type === 'credit_card' && $event->transaction_status === 'capture';
            $result = $this->midtrans->reverse($order, $locked->request_number, "Pembatalan {$locked->request_number}", $void);
            $context = ['request' => $locked->request_number, 'order' => $order->order_number, 'total' => (int) $order->total, 'payment_type' => $event->payment_type, 'via' => $result['via']];

            if (! $result['ok']) {
                $locked->forceFill(['auto_refund_status' => 'failed', 'auto_refund_error' => mb_substr($result['message'], 0, 190), 'auto_refund_at' => now()])->save();
                AuditLog::record('refund.auto_failed', $order, [...$context, 'error' => $result['message']], $actor?->id);
                $this->notifier->toRoles(['store-admin'], new StaffEvent('refund_pending', 'cancellation', $locked->request_number, "Refund otomatis pesanan {$order->order_number} gagal. Coba lagi, atau kembalikan manual bila tidak tercatat di Midtrans", $result['message']), $actor);

                return 'failed';
            }

            $locked->forceFill(['auto_refund_at' => now()]);
            $this->completeCancellation($locked, $order, "Refund otomatis {$result['via']}", $context, $actor);

            return 'done';
        });
    }

    /**
     * Diterima Midtrans = dana dikembalikan (sama artinya dengan menandai manual). Tiba di pelanggan bergantung metode dan bank.
     *
     * @param  array<string, mixed>  $context
     */
    private function completeCancellation(CancellationRequest $locked, Order $order, string $reason, array $context, ?User $actor): void
    {
        $locked->forceFill(['status' => CancellationRequest::REFUNDED, 'refunded_at' => now(), 'auto_refund_status' => 'done', 'auto_refund_error' => null])->save();
        $order->forceFill(['status' => Order::REFUNDED, 'payment_status' => 'refunded'])->save();
        $order->histories()->create(['status_type' => 'payment', 'from_status' => 'refund_pending', 'to_status' => 'refunded', 'source' => 'midtrans_refund', 'actor_user_id' => $actor?->id, 'reason' => $reason]);
        $order->histories()->create(['status_type' => 'order', 'from_status' => Order::CANCELLED, 'to_status' => Order::REFUNDED, 'source' => 'midtrans_refund', 'actor_user_id' => $actor?->id]);
        AuditLog::record('refund.auto_done', $order, $context, $actor?->id);
        $this->customers->cancellation($locked, 'refunded');
    }

    // ---------- refund per barang (D-246) ----------

    /** Saklar terpisah dari pembatalan: `refund.auto_refund_enabled`, bawaan mati. */
    public static function itemEnabled(): bool
    {
        return (string) (Setting::where('key', 'refund.auto_refund_enabled')->value('value') ?? '0') === '1';
    }

    /** Metode bayar asal yang akan menerima dana refund per barang lewat Midtrans, atau null bila dananya ditransfer manual (D-246). */
    public function methodFor(Order $order): ?string
    {
        return self::itemEnabled() && $this->eligible($order) ? $this->paidEvent($order)?->payment_type : null;
    }

    /**
     * Tombol "Kembalikan lewat Midtrans" tampil: saklar menyala, pengajuan disetujui dengan pilihan dana kembali, barang yang wajib
     * kembali sudah diperiksa sesuai atau dikecualikan (D-270), belum pernah berhasil, dan metode bayar pesanan punya Refund API.
     */
    public function availableForRefund(Refund $refund): bool
    {
        return self::itemEnabled() && $refund->status === Refund::APPROVED && $refund->customer_choice === 'refund' && $refund->auto_refund_status !== 'done'
            && $refund->goodsBackProblem() === null && $this->eligible($refund->order);
    }

    /**
     * Mengembalikan dana satu pengajuan refund lewat Midtrans, sebesar yang diterima pelanggan (nilai disetujui + ongkir yang ikut - ongkir
     * retur), dihitung dari database. Kunci baris menahan klik ganda dan tanda manual bersamaan; `refund_key` = nomor refund membuat
     * percobaan ulang aman di sisi Midtrans. Hanya lewat tombol staf, tanpa percobaan ulang di latar belakang. Gagal = CS transfer manual.
     *
     * @return string `skipped` (tidak berlaku), `done`, atau `failed`
     */
    public function attemptRefund(Refund $refund, User $actor): string
    {
        return DB::transaction(function () use ($refund, $actor) {
            $locked = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $order = Order::whereKey($locked->order_id)->lockForUpdate()->firstOrFail();

            if ($locked->status === Refund::APPROVED && ($problem = $locked->goodsBackProblem())) {
                throw ValidationException::withMessages(['refund' => $problem]);
            }

            if (! $this->availableForRefund($locked)) {
                return 'skipped';
            }

            $amount = $locked->totalRefund();
            $event = $this->paidEvent($order);
            $result = $this->midtrans->reverse($order, $locked->refund_number, "Refund {$locked->refund_number}", false, $amount);
            $context = ['refund' => $locked->refund_number, 'order' => $order->order_number, 'amount' => $amount, 'payment_type' => $event?->payment_type];

            if (! $result['ok']) {
                $locked->forceFill(['auto_refund_status' => 'failed', 'auto_refund_error' => mb_substr($result['message'], 0, 190), 'auto_refund_at' => now()])->save();
                AuditLog::record('refund.item_auto_failed', $locked, [...$context, 'error' => $result['message']], $actor->id);
                $this->notifier->toRoles(['customer-service'], new StaffEvent('refund_approved', 'refund', $locked->refund_number, "Refund {$locked->refund_number} lewat Midtrans gagal. Coba lagi, atau transfer manual bila tidak tercatat di Midtrans", $result['message']), $actor);

                return 'failed';
            }

            $locked->forceFill(['auto_refund_at' => now()]);
            $this->completeRefund($locked, 'Refund otomatis lewat Midtrans', $context, $actor);

            return 'done';
        });
    }

    /**
     * Diterima Midtrans = dana dikembalikan. Tiba di pelanggan bergantung metode dan bank. Status pesanan tidak berubah (per barang).
     *
     * @param  array<string, mixed>  $context
     */
    private function completeRefund(Refund $locked, string $reason, array $context, User $actor): void
    {
        $locked->forceFill([
            'status' => Refund::REFUNDED, 'refund_method' => 'midtrans', 'refund_reference' => 'Midtrans refund', 'refunded_at' => now(), 'refunded_by_user_id' => $actor->id,
            'auto_refund_status' => 'done', 'auto_refund_error' => null,
        ])->save();
        $locked->logHistory(Refund::APPROVED, Refund::REFUNDED, 'midtrans_refund', $actor->id, $reason);
        AuditLog::record('refund.item_auto_done', $locked, $context, $actor->id);
        $this->customers->refund($locked, 'refunded');
    }

    // ---------- keterangan dana dan cek status (D-290) ----------

    /** Tombol "Cek status" berlaku: metodenya bisa direfund lewat Midtrans, dan dananya menunggu atau pernah dicoba lewat Midtrans. */
    public function canCheck(Refund|CancellationRequest $request, Order $order): bool
    {
        $waiting = $request instanceof Refund
            ? $request->status === Refund::APPROVED && $request->goodsBackProblem() === null
            : $request->status === CancellationRequest::APPROVED && $order->payment_status === 'refund_pending';

        return (! $request instanceof Refund || $request->customer_choice === 'refund') && ($waiting || $request->auto_refund_status !== null) && $this->eligible($order);
    }

    /**
     * Menanyakan ke Midtrans apakah dana pengajuan ini sudah kembali. Hanya membaca, tidak pernah mengirim refund, dan berlaku juga saat
     * saklar refund otomatis mati. Bila dananya ternyata sudah kembali, pengajuan ditandai selesai sekali saja supaya tidak ditransfer lagi.
     *
     * @return string|null null = tidak berlaku; `completed` (baru ditandai selesai), `returned` (sudah selesai dan cocok), `double`
     *                     (selesai manual tetapi juga kembali lewat Midtrans), `not_found`, atau `unknown` (Midtrans tidak terjangkau)
     */
    public function check(Refund|CancellationRequest $request, User $actor): ?string
    {
        $order = Order::whereKey($request->order_id)->firstOrFail();

        if (! $this->canCheck($request, $order)) {
            return null;
        }

        $item = $request instanceof Refund;
        $key = $item ? $request->refund_number : $request->request_number;
        $amount = $item ? $request->totalRefund() : null;
        $type = $this->paidEvent($order)?->payment_type;
        // Transaksi kartu yang pernah dibayar lalu berstatus `cancel` berarti sudah di-void.
        $record = $this->midtrans->refundRecord($order, $key, $amount, $type === 'credit_card');

        return DB::transaction(function () use ($request, $actor, $item, $key, $amount, $type, $record) {
            // Urutan kunci sama dengan attempt() dan attemptRefund().
            if ($item) {
                $locked = Refund::whereKey($request->id)->lockForUpdate()->firstOrFail();
                $order = Order::whereKey($locked->order_id)->lockForUpdate()->firstOrFail();
            } else {
                $order = Order::whereKey($request->order_id)->lockForUpdate()->firstOrFail();
                $locked = CancellationRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            }

            $outcome = match (true) {
                $record['returned'] === null => 'unknown',
                $record['returned'] === false => 'not_found',
                $locked->status !== 'refunded' => $this->canCheck($locked, $order) ? 'completed' : 'returned',
                $locked->auto_refund_status === 'done' => 'returned',
                default => 'double',
            };
            AuditLog::record('refund.status_checked', $locked, ['refund' => $key, 'order' => $order->order_number, 'midtrans_status' => $record['status'], 'outcome' => $outcome], $actor->id);

            if ($outcome === 'completed') {
                $context = [$item ? 'refund' : 'request' => $key, 'order' => $order->order_number, $item ? 'amount' : 'total' => $amount ?? (int) $order->total, 'payment_type' => $type, 'via' => 'status_check'];
                $locked instanceof Refund
                    ? $this->completeRefund($locked, 'Cek status: dana sudah tercatat kembali di Midtrans', $context, $actor)
                    : $this->completeCancellation($locked, $order, 'Cek status: dana sudah tercatat kembali di Midtrans', $context, $actor);
            }

            return $outcome;
        });
    }

    /** Dananya kembali lewat Midtrans: yang sudah selesai menurut catatan, yang belum menurut saklar, metode bayar, dan percobaan sebelumnya. */
    private function viaMidtrans(Refund|CancellationRequest $request, Order $order): bool
    {
        if ($request->status === 'refunded') {
            return $request->auto_refund_status === 'done';
        }

        return ($request instanceof Refund ? self::itemEnabled() : self::enabled()) && $this->eligible($order);
    }

    /** Pengajuan ini mengembalikan uang: refund dengan pilihan dana, atau pembatalan pesanan terbayar yang sudah disetujui. */
    private function hasPayout(Refund|CancellationRequest $request, Order $order): bool
    {
        return $request instanceof Refund
            ? $request->customer_choice === 'refund' && ! in_array($request->status, [Refund::REJECTED, Refund::CANCELLED], true)
            : in_array($request->status, [CancellationRequest::APPROVED, CancellationRequest::REFUNDED], true) && in_array($order->payment_status, ['refund_pending', 'refunded'], true);
    }

    /**
     * Keterangan dana untuk staf: metode, status proses, waktu tiap langkah, dan nomor untuk dicari di dashboard Midtrans.
     *
     * @return array<string, mixed>|null null = pengajuan tanpa dana kembali
     */
    public function payout(Refund|CancellationRequest $request, Order $order): ?array
    {
        if (! $this->hasPayout($request, $order)) {
            return null;
        }

        $item = $request instanceof Refund;
        $midtrans = $this->viaMidtrans($request, $order);
        $attempted = $request->auto_refund_status !== null;
        $event = $midtrans || $attempted ? $this->paidEvent($order) : null;
        $lastCheck = $attempted || $midtrans ? AuditLog::whereMorphedTo('auditable', $request)->where('action', 'refund.status_checked')->latest('id')->first() : null;

        return [
            'method' => $midtrans ? 'midtrans' : 'manual',
            'state' => match (true) {
                $request->status === 'refunded' => 'done',
                $item && $request->isOpen() => 'review',
                $item && $request->goodsBackProblem() !== null => 'waiting_goods',
                $request->auto_refund_status === 'failed' => str_starts_with((string) $request->auto_refund_error, MidtransService::UNCERTAIN) ? 'check' : 'failed',
                default => 'ready',
            },
            'total' => $item ? $request->totalRefund() : (int) $order->total,
            'arrival' => $this->arrival($order, $midtrans),
            'steps' => array_values(array_filter([
                ['key' => 'approved', 'at' => $item ? $request->decided_at : $request->store_approved_at],
                $item && $request->needsGoodsBack() ? ['key' => 'goods', 'at' => $request->returnShipment?->isGood() ? $request->returnShipment->received_at : null] : null,
                $midtrans || $attempted ? ['key' => 'sent', 'at' => $request->auto_refund_at] : null,
                ['key' => 'done', 'at' => $request->refunded_at],
            ])),
            'error' => $request->auto_refund_error,
            'reference' => $item && ! $midtrans ? $request->refund_reference : null,
            'midtrans' => $event ? [
                'order_id' => $order->midtransOrderId(),
                'transaction_id' => $event->transaction_id,
                'refund_key' => $item ? $request->refund_number : $request->request_number,
                'payment_type' => $event->payment_type,
            ] : null,
            'can_check' => $this->canCheck($request, $order),
            'last_check' => $lastCheck ? ['at' => $lastCheck->created_at, 'status' => $lastCheck->changes['midtrans_status'] ?? null, 'outcome' => $lastCheck->changes['outcome'] ?? null] : null,
        ];
    }

    /**
     * Keterangan dana untuk pelanggan: berapa, ke mana, kapan, dan status. Tanpa nomor transaksi dan tanpa pesan galat Midtrans.
     *
     * @return array{state: string, total: int, to: string, arrival: string, at: mixed}|null
     */
    public function customerPayout(Refund|CancellationRequest $request, Order $order): ?array
    {
        if (! $this->hasPayout($request, $order)) {
            return null;
        }

        $midtrans = $this->viaMidtrans($request, $order);

        return [
            'state' => match (true) {
                $request->status === 'refunded' => 'done',
                $request instanceof Refund && $request->isOpen() => 'review',
                $request instanceof Refund && $request->goodsBackProblem() !== null => 'waiting_goods',
                default => 'processing',
            },
            'total' => $request instanceof Refund ? $request->totalRefund() : (int) $order->total,
            'to' => $midtrans ? (string) $this->paidEvent($order)?->payment_type : 'manual',
            'arrival' => $this->arrival($order, $midtrans),
            'at' => $request->refunded_at,
        ];
    }

    /** Kunci teks perkiraan dana tiba (RISET_BIAYA_REFUND_MIDTRANS.md bagian 3). QRIS dibedakan on-us dan off-us bila Midtrans menyebutnya. */
    private function arrival(Order $order, bool $midtrans): string
    {
        if (! $midtrans) {
            return 'manual';
        }

        $event = $this->paidEvent($order);
        $type = (string) $event?->payment_type;

        return $type === 'qris' ? (['on-us' => 'qris_on', 'off-us' => 'qris_off'][$event?->payload['transaction_type'] ?? ''] ?? 'qris') : $type;
    }
}
