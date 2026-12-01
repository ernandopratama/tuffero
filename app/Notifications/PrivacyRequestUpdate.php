<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Kabar ke pelanggan bahwa permintaan data pribadinya (D-186) sudah diproses. Tanpa data pribadi lain di isi email. */
class PrivacyRequestUpdate extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $name, private readonly string $result, private readonly ?string $note = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting('Halo '.$this->name.',');

        return match ($this->result) {
            'export' => $mail->subject('Salinan data Anda di Tuffero sudah siap')
                ->line('Salinan data pribadi Anda sudah siap. Unduh dari halaman Akun, bagian Data pribadi, dalam 7 hari.')
                ->action('Buka Akun', url('/akun')),
            'erase' => $mail->subject('Akun Tuffero Anda sudah dihapus')
                ->line('Akun Anda sudah dihapus sesuai permintaan. Riwayat pesanan tetap disimpan untuk pembukuan, tanpa nama, email, nomor HP, dan alamat jalan Anda.'),
            default => $mail->subject('Permintaan data Anda di Tuffero')
                ->line('Permintaan data pribadi Anda belum bisa kami proses.')
                ->line('Alasan: '.$this->note)
                ->line('Hubungi CS Tuffero bila ada pertanyaan.'),
        };
    }
}
