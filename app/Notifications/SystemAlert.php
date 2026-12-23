<?php

namespace App\Notifications;

use App\Notifications\Channels\WebPushChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Peringatan kesehatan sistem untuk Super Admin (email dan lonceng), dikirim `system:alert` saat pemeriksaan baru menjadi
 * Bermasalah: backup gagal atau terlambat, disk, penjadwal, antrean, galat aplikasi. Isinya hanya label dan detail pemeriksaan,
 * yang sejak awal tidak memuat kunci atau data pelanggan.
 */
class SystemAlert extends Notification
{
    /** @param  list<array{key: string, label: string, status: string, detail: string}>  $checks */
    public function __construct(private readonly array $checks) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'database', WebPushChannel::class];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Peringatan sistem Tuffero: '.collect($this->checks)->pluck('label')->implode(', '))
            ->greeting('Halo '.$notifiable->name.',')
            ->line('Pemeriksaan berikut Bermasalah di '.config('app.url').' ('.app()->environment().'):');

        foreach ($this->checks as $check) {
            $mail->line('- '.$check['label'].': '.$check['detail']);
        }

        return $mail->action('Buka Kesehatan sistem', url('/admin/sistem-server'))
            ->line('Email ini dikirim sekali per masalah; berikutnya hanya bila masalah lain muncul atau masalah ini kembali setelah pulih.');
    }

    /** @return array<string, string> Bentuk sama dengan StaffEvent supaya tampil di lonceng. */
    public function toArray(object $notifiable): array
    {
        return [
            // Kunci pemeriksaan ikut di sini karena dipakai sebagai tag push: masalah berbeda tidak saling menimpa di HP.
            'event' => 'system_alert:'.collect($this->checks)->pluck('key')->implode(','),
            'kind' => 'system',
            'label' => '',
            'title' => 'Sistem bermasalah: '.collect($this->checks)->pluck('label')->implode(', '),
            'excerpt' => mb_strimwidth(collect($this->checks)->pluck('detail')->implode(' '), 0, 400, '...'),
        ];
    }
}
