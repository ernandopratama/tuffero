<?php

namespace App\Notifications\Channels;

use App\Jobs\SendStaffWebPush;
use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Notifications\Notification;

/**
 * Kanal Web Push untuk notifikasi lonceng staf (D-202). Hanya memasukkan job ke antrean; pengiriman ke layanan push
 * berjalan di pekerja antrean supaya permintaan HTTP tidak menunggu. Notifikasi yang dimatikan staf sudah disaring
 * StaffNotifier sebelum sampai ke sini, jadi lonceng dan push memakai daftar mute yang sama.
 */
class WebPushChannel
{
    public function __construct(private readonly WebPushService $push) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! method_exists($notification, 'toArray') || ! $this->push->enabled()
            || ! $notifiable->pushSubscriptions()->exists()) {
            return;
        }

        $data = $notification->toArray($notifiable);

        // Hanya judul (tanpa excerpt): tampil di layar kunci HP, dan ringkasan kadang memuat nama pelanggan (D-202 §7 butir 2).
        SendStaffWebPush::dispatch($notifiable->id, [
            'title' => 'Tuffero Admin',
            'body' => mb_strimwidth((string) ($data['title'] ?? 'Ada notifikasi baru'), 0, 160, '...'),
            'notification_id' => (string) $notification->id,
            'tag' => (string) ($data['event'] ?? 'tuffero'),
        ]);
    }
}
