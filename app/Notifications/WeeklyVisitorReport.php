<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Laporan pengunjung mingguan (D-184), Senin 08.00 WIB ke Super Admin, Pemilik, dan Admin Toko yang aktif. Isinya hanya angka
 * yang juga ada di halaman Pengunjung: tanpa omzet, tanpa IP, tanpa nama pelanggan.
 */
class WeeklyVisitorReport extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  array<string, mixed>  $week  Hasil VisitorReport::weekly() */
    public function __construct(private readonly array $week) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $n = fn (int $v) => number_format($v, 0, ',', '.');
        $k = $this->week['kpis'];
        $period = CarbonImmutable::parse($this->week['from'])->locale('id')->translatedFormat('j M').' - '.CarbonImmutable::parse($this->week['to'])->locale('id')->translatedFormat('j M Y');
        $change = $k['visitors_prev'] > 0 ? round(($k['visitors'] - $k['visitors_prev']) / $k['visitors_prev'] * 100) : null;

        $mail = (new MailMessage)
            ->subject("Laporan pengunjung Tuffero {$period}")
            ->greeting('Halo '.$notifiable->name.',')
            ->line("Ringkasan pengunjung toko {$period} (WIB):")
            ->line('- Pengunjung: '.$n($k['visitors']).($change === null ? '' : ' ('.($change >= 0 ? '+' : '').$change.'% dari minggu sebelumnya)'))
            ->line('- Halaman dibuka: '.$n($k['pageviews']))
            ->line('- Alamat rusak (404) dibuka: '.$n($k['not_found']))
            ->line('- Keranjang ditinggal pelanggan yang masuk: '.$n($this->week['carts']))
            ->line('Corong belanja:');

        foreach ($this->week['funnel'] as $step) {
            $mail->line('- '.$step['label'].': '.$n($step['value']));
        }

        foreach (['pages' => 'Halaman terpopuler', 'sources' => 'Asal kunjungan'] as $key => $title) {
            if ($this->week[$key]) {
                $mail->line($title.': '.implode(', ', array_map(fn (array $row) => $row['label'].' ('.$n($row['value']).')', $this->week[$key])));
            }
        }

        return $mail->action('Buka halaman Pengunjung', url('/admin/pengunjung'))
            ->line('Pengunjung dihitung unik per hari, tanpa cookie.');
    }
}
