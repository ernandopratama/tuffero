<?php

namespace App\Services;

use App\Models\Order;
use App\Notifications\StaffEvent;
use Illuminate\Support\Facades\DB;

/**
 * Menutup pesanan yang lewat batas bayar dan melepas stoknya (TRX-06).
 */
class OrderExpiryService
{
    /** Menit sesudah batas bayar untuk menunggu gateway yang tidak menjawab, sebelum stok tetap dilepas (D-169, disetujui 30 Nov 2026). */
    public const GATEWAY_GRACE_MINUTES = 60;

    public function __construct(private InventoryService $inventory, private VoucherService $vouchers, private StaffNotifier $notifier) {}

    public function expireDue(): int
    {
        $expired = 0;

        // Menunggu persetujuan yang lewat tenggat tinjau juga ditutup supaya stok tidak tertahan (D-132).
        Order::whereIn('status', [Order::PENDING_PAYMENT, Order::AWAITING_APPROVAL])
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $id) use (&$expired) {
                // Panggilan jaringan di luar transaksi, supaya baris pesanan tidak terkunci selama menunggu gateway.
                $state = $this->gatewayState(Order::findOrFail($id));

                if ($state === 'wait') {
                    return;
                }

                $closed = DB::transaction(function () use ($id) {
                    $order = Order::whereKey($id)->lockForUpdate()->firstOrFail();

                    // Diperiksa ulang di dalam kunci: pembayaran bisa saja masuk lebih dulu.
                    $from = $order->status;
                    if (! in_array($from, [Order::PENDING_PAYMENT, Order::AWAITING_APPROVAL], true)) {
                        return 0;
                    }
                    $note = $from === Order::AWAITING_APPROVAL ? 'Batas tinjau lewat' : 'Batas bayar lewat';

                    $this->inventory->releaseOrder($order, $note);
                    $this->vouchers->release($order);

                    $order->update(['status' => Order::EXPIRED, 'payment_status' => 'expired']);
                    $order->histories()->create(['status_type' => 'order', 'from_status' => $from, 'to_status' => Order::EXPIRED, 'source' => 'system', 'reason' => $from === Order::AWAITING_APPROVAL ? $note : null]);

                    return 1;
                }, 3);

                $expired += $closed;

                if ($closed && $state === 'unverified') {
                    $order = Order::findOrFail($id);
                    $this->notifier->toRoles(['store-admin'], new StaffEvent('payment_unverified', 'order', $order->order_number, "Pesanan {$order->order_number} ditutup tanpa jawaban gateway pembayaran. Cek dashboard gateway; bila sudah dibayar, refund manual.", $order->customer_name));
                }
            });

        return $expired;
    }

    /**
     * Pesanan yang pembayarannya sudah dibuat ditanyakan dulu ke gatewaynya: notifikasi yang hilang tidak boleh membuat
     * pesanan lunas ikut kedaluwarsa. `expire` = boleh ditutup, `wait` = coba lagi di jadwal berikutnya (atau sudah lunas),
     * `unverified` = tenggang habis, tutup dan beri tahu Admin Toko.
     *
     * @return 'expire'|'wait'|'unverified'
     */
    private function gatewayState(Order $order): string
    {
        if ($order->status !== Order::PENDING_PAYMENT || (! $order->payment_url && ! $order->snap_token)) {
            return 'expire';
        }

        // Galat apa pun saat memeriksa satu pesanan tidak boleh menghentikan penutupan pesanan lain.
        $state = rescue(fn () => PaymentGateways::service(PaymentGateways::for($order))->expiryState($order), 'unknown');

        return match (true) {
            $state === 'paid' => 'wait',
            $state === 'closed' => 'expire',
            $order->expires_at->lte(now()->subMinutes(self::GATEWAY_GRACE_MINUTES)) => 'unverified',
            default => 'wait',
        };
    }
}
