<?php

namespace App\Services;

use App\Jobs\SendCustomerWhatsApp;
use App\Models\CustomerNotification;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;

/**
 * Titik pengiriman WhatsApp ke pelanggan (tamu yang nomornya lolos OTP, lihat CustomerNotifier). Hanya bila master koneksi
 * (`connection.channels`, ConnectionChannels) mengizinkan WhatsApp. Nama template diisi Super Admin di Pengaturan, tidak di kode.
 * - Pembatalan dan refund (`notifications.customer_whatsapp_template`): {{1}} nomor pesanan, {{2}} status.
 * - Nomor resi (`notifications.customer_whatsapp_shipped_template`): {{1}} nomor pesanan, {{2}} kurir, {{3}} nomor resi,
 *   {{4}} tautan status pesanan bertanda tangan (D-272). Tanpa alamat atau data pribadi lain.
 * - Pesanan sampai (`notifications.customer_whatsapp_delivered_template`, D-264): {{1}} nomor pesanan, {{2}} tautan penilaian
 *   bertanda tangan.
 * - Pembayaran diterima (`notifications.customer_whatsapp_paid_template`, D-271): {{1}} nomor pesanan, {{2}} total, {{3}} tautan
 *   status pesanan.
 * Bahasa mengikuti pesanan. Diuji ke Meta sungguhan 30 Nov 2026: kedua template sampai dalam bahasa id dan en.
 */
class CustomerWhatsApp
{
    public const TEMPLATE = 'notifications.customer_whatsapp_template';

    public const SHIPPED_TEMPLATE = 'notifications.customer_whatsapp_shipped_template';

    public const DELIVERED_TEMPLATE = 'notifications.customer_whatsapp_delivered_template';

    public const PAID_TEMPLATE = 'notifications.customer_whatsapp_paid_template';

    public static function enabled(): bool
    {
        return ConnectionChannels::whatsapp();
    }

    /** Master koneksi mengizinkan WhatsApp, template untuk pesan ini terisi, dan kunci Meta ada. Bila tidak, CustomerNotifier memakai email. */
    public function ready(string $message): bool
    {
        $config = config('services.whatsapp');

        return self::enabled() && $this->template($message) !== '' && filled($config['token'] ?? null) && filled($config['phone_number_id'] ?? null);
    }

    /** @return string `queued`, atau `skipped` bila template atau kunci Meta belum ada */
    public function send(CustomerNotification $notification): string
    {
        $config = config('services.whatsapp');

        if ($this->template($notification->message) === '' || blank($config['token'] ?? null) || blank($config['phone_number_id'] ?? null)) {
            return CustomerNotification::SKIPPED;
        }

        // Hanya id yang masuk antrean: token dan nomor dibaca saat job berjalan, tidak tersimpan di tabel jobs.
        SendCustomerWhatsApp::dispatch($notification->id);

        return CustomerNotification::QUEUED;
    }

    /** Dipanggil job di antrean. Galat dilempar supaya antrean mencoba ulang dan akhirnya menandai `failed`. */
    public function deliver(CustomerNotification $notification): void
    {
        $config = config('services.whatsapp');
        $order = $notification->order;
        $locale = CustomerNotifier::locale($order);
        $ref = (string) $notification->reference;

        $values = match ($notification->message) {
            'order_paid' => [$order->order_number, $ref, $order->statusUrl($locale)],
            'order_shipped' => [$order->order_number, CustomerNotifier::courier($order), $ref, $order->statusUrl($locale)],
            'order_delivered' => [$order->order_number, $order->reviewUrl($locale)],
            default => [$order->order_number, trans("customer_mail.messages.{$notification->message}.status", ['order' => $order->order_number, 'ref' => $ref], $locale)],
        };

        Http::withToken($config['token'])
            ->timeout(10)
            ->post("https://graph.facebook.com/{$config['graph_version']}/{$config['phone_number_id']}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => ltrim($order->customer_phone, '+'),
                'type' => 'template',
                'template' => ['name' => $this->template($notification->message), 'language' => ['code' => $locale], 'components' => [['type' => 'body', 'parameters' => array_map(
                    fn (string $text) => ['type' => 'text', 'text' => $text],
                    $values,
                )]]],
            ])
            ->throw();

        CustomerNotification::whereKey($notification->id)->update(['status' => CustomerNotification::SENT, 'error' => null]);
    }

    private function template(string $message): string
    {
        $key = match ($message) {
            'order_paid' => self::PAID_TEMPLATE,
            'order_shipped' => self::SHIPPED_TEMPLATE,
            'order_delivered' => self::DELIVERED_TEMPLATE,
            default => self::TEMPLATE,
        };

        return (string) Setting::where('key', $key)->value('value');
    }
}
