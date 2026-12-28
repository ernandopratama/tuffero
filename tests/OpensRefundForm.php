<?php

namespace Tests;

use App\Models\Complaint;
use App\Models\Order;

/** D-282: form refund hanya menerima pesanan yang laporannya sudah dibuka CS. Untuk tes yang menguji hal lain. */
trait OpensRefundForm
{
    protected function openForm(Order $order): Order
    {
        if (! Complaint::active()->where('order_id', $order->id)->exists()) {
            Complaint::create([
                'complaint_number' => 'KM2612-'.str_pad((string) (Complaint::count() + 1), 6, '0', STR_PAD_LEFT), 'order_id' => $order->id, 'status' => Complaint::OPENED,
                'reason_type' => 'damaged', 'message' => 'Kemasan penyok saat tiba.', 'reported_at' => now(), 'due_at' => now()->addDay(), 'opened_at' => now(), 'expires_at' => now()->addDays(3),
            ]);
        }

        return $order;
    }
}
