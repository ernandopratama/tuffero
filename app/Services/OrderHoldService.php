<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderCancellationRequest as CancellationRequest;
use App\Models\User;
use App\Notifications\StaffEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hold pesanan. Otomatis: pengajuan batal yang masih terbuka (OrderStatusService menolak memproses dan mengirim). Manual: staf menahan
 * pesanan tanpa pengajuan (`orders.hold_manage`, Admin Toko dan Super Admin). Melepas hold otomatis hanya Super Admin
 * (`orders.hold_release_cancellation`) dan ikut menutup pengajuannya dengan alasan yang sama. Status pesanan, pembayaran, dan stok
 * tidak pernah diubah di sini.
 */
class OrderHoldService
{
    public function __construct(private StaffNotifier $notifier, private CustomerNotifier $customers) {}

    public function hold(Order $order, string $reason, User $actor): Order
    {
        return DB::transaction(function () use ($order, $reason, $actor) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [Order::PAID, Order::PROCESSING], true)) {
                throw ValidationException::withMessages(['hold' => 'Hanya pesanan dibayar yang belum dikirim yang bisa ditahan.']);
            }

            if ($locked->held_at !== null) {
                throw ValidationException::withMessages(['hold' => 'Pesanan ini sudah ditahan.']);
            }

            $locked->forceFill(['held_at' => now(), 'held_by_user_id' => $actor->id, 'hold_reason' => $reason])->save();
            AuditLog::record('order.hold_placed', $locked, ['reason' => $reason], $actor->id);
            $this->notifier->toRoles(['store-admin', 'warehouse'], new StaffEvent('order_hold', 'order', $locked->order_number, "Pesanan {$locked->order_number} ditahan staf. Jangan dikemas atau dikirim dulu", $reason), $actor);

            return $locked;
        }, 3);
    }

    /**
     * Melepas semua hold pesanan ini. Izin diperiksa untuk setiap jenis hold sebelum ada yang berubah. Kedua kalinya ditolak tanpa mengubah data.
     */
    public function release(Order $order, string $reason, User $actor): Order
    {
        $closed = DB::transaction(function () use ($order, $reason, $actor) {
            // Urutan kunci sama dengan CancellationService: pesanan dulu, lalu pengajuan.
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $open = $locked->cancellationRequests()->whereIn('status', CancellationRequest::OPEN)->lockForUpdate()->get();
            $manual = $locked->held_at !== null;

            if ($open->isEmpty() && ! $manual) {
                throw ValidationException::withMessages(['hold' => 'Pesanan ini tidak sedang ditahan.']);
            }

            if ($open->isNotEmpty() && ! $actor->can('orders.hold_release_cancellation')) {
                throw new AuthorizationException('Hold dari pengajuan pembatalan hanya bisa dilepas Super Admin.');
            }

            if ($manual && ! $actor->can('orders.hold_manage')) {
                throw new AuthorizationException('Anda tidak berhak melepas hold manual.');
            }

            foreach ($open as $request) {
                $request->forceFill([
                    'status' => CancellationRequest::REJECTED,
                    'rejected_by_user_id' => $actor->id,
                    'rejected_at' => now(),
                    'rejection_reason' => $reason,
                ])->save();
            }

            $locked->forceFill(['held_at' => null, 'held_by_user_id' => null, 'hold_reason' => null])->save();

            AuditLog::record('order.hold_released', $locked, [
                'reason' => $reason,
                'manual' => $manual,
                'closed_requests' => $open->pluck('request_number')->all(),
            ], $actor->id);
            $this->notifier->toRoles(['store-admin', 'warehouse'], new StaffEvent('order_hold_released', 'order', $locked->order_number, "Hold pesanan {$locked->order_number} dilepas. Pesanan boleh diproses lagi", $reason), $actor);

            return $open;
        }, 3);

        // Email lewat antrean setelah commit (CustomerNotifier); alasan staf tidak ikut dikirim, sama seperti penolakan biasa.
        foreach ($closed as $request) {
            $this->customers->cancellation($request, 'rejected');
        }

        return $order->fresh();
    }
}
