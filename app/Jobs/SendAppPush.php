<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\AppPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Mengirim satu kabar push ke aplikasi toko milik seorang member (D-224). Dijalankan setelah transaksi pemanggil commit; token
 * perangkat dibaca saat job berjalan, tidak ikut tersimpan di tabel `jobs`.
 */
class SendAppPush implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /** @param  array<string, string>  $params */
    public function __construct(public readonly int $userId, public readonly string $message, public readonly array $params, public readonly string $path = '/akun/pesanan')
    {
        $this->afterCommit();
    }

    public function handle(AppPushService $push): void
    {
        $user = User::find($this->userId);
        if ($user) {
            $push->send($user, $this->message, $this->params, $this->path);
        }
    }
}
