<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Mengirim satu notifikasi Web Push ke semua perangkat seorang staf (D-202). Dijalankan setelah transaksi pemanggil
 * commit, jadi push tidak keluar untuk perubahan yang dibatalkan. Isinya hanya judul tanpa data pelanggan; kunci
 * langganan dibaca saat job berjalan, tidak ikut tersimpan di tabel `jobs`.
 */
class SendStaffWebPush implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /** @param  array{title: string, body: string, notification_id?: string, tag?: string}  $payload */
    public function __construct(public readonly int $userId, public readonly array $payload)
    {
        $this->afterCommit();
    }

    public function handle(WebPushService $push): void
    {
        $user = User::find($this->userId);
        if ($user) {
            $push->send($user, $this->payload);
        }
    }
}
