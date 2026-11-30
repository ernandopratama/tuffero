<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email perubahan sensitif untuk Super Admin (D-176). Versi loncengnya dikirim langsung sebagai StaffEvent. */
class SecurityChangeMail extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(private readonly string $heading, private readonly string $by, private readonly string $time) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Perubahan sensitif Tuffero: '.$this->heading)
            ->greeting('Halo '.$notifiable->name.',')
            ->line($this->heading)
            ->line($this->by.'. Waktu: '.$this->time.'. Lingkungan: '.app()->environment().'.')
            ->action('Buka Audit Log', url('/admin/audit-log'))
            ->line('Bukan Anda atau tim yang melakukannya? Segera ganti password, keluarkan perangkat lain di halaman Profil, dan periksa akun serta role.');
    }
}
