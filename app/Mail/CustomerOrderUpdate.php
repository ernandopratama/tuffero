<?php

namespace App\Mail;

use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\Setting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Throwable;

/**
 * Kabar pembatalan, refund, atau nomor resi untuk pelanggan (CustomerNotifier). Hanya string yang diserialisasi ke antrean, bukan model,
 * supaya data pesanan lain tidak ikut tersimpan di tabel jobs. Teks di lang/{id,en}/customer_mail.php; bahasa dari Mail::locale().
 */
class CustomerOrderUpdate extends Mailable implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public readonly string $messageKey, public readonly string $orderNumber, public readonly ?string $reference = null, public readonly ?int $notificationId = null, public readonly ?string $courier = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->line('subject'));
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.customer-order-update',
            text: 'emails.customer-order-update-text',
            with: [
                'subjectLine' => $this->line('subject'),
                'status' => $this->line('status'),
                'next' => $this->line('next'),
                'orderNumber' => $this->orderNumber,
                'reference' => $this->reference,
                // Pesan resi memakai label "Nomor resi"; pesan lain "Nomor pengajuan".
                'referenceLabel' => trans()->has("customer_mail.messages.{$this->messageKey}.reference_label") ? $this->line('reference_label') : __('customer_mail.reference'),
                // Id baris jejak: pendengar MessageSent memakainya untuk menandai `sent`. Alamat tautannya di checkUrl().
                'notificationId' => $this->notificationId,
                // Pesan boleh punya tautan dan label tombol sendiri (pengingat ulasan member ke Penilaian Saya); bawaannya Cek Pesanan.
                'checkUrl' => $this->checkUrl(),
                'checkLabel' => $this->hasLine('button') ? $this->line('button') : __('customer_mail.check'),
                'whatsapp' => (string) Setting::where('key', 'contact.whatsapp_number')->value('value'),
            ],
        );
    }

    /** Dipanggil antrean setelah semua percobaan gagal. Hanya nama kelas galat yang disimpan. */
    public function failed(Throwable $e): void
    {
        if ($this->notificationId) {
            CustomerNotification::whereKey($this->notificationId)->update(['status' => CustomerNotification::FAILED, 'error' => mb_substr(class_basename($e), 0, 60)]);
        }
    }

    private function checkUrl(): string
    {
        $locale = app()->getLocale();
        $order = $this->hasLine('path') ? null : Order::where('order_number', $this->orderNumber)->first();

        return match (true) {
            $order === null => url($this->hasLine('path') ? $this->line('path') : '/cek-pesanan').'?lang='.$locale,
            // Pesanan sampai (D-264): langsung ke form penilaian, sama dengan tautan WhatsApp.
            $this->messageKey === 'order_delivered' => $order->reviewUrl($locale),
            // Menilai dan mengunduh resi retur butuh akses penuh, jadi tetap lewat Cek Pesanan.
            in_array($this->messageKey, ['review_reminder', 'refund_return_label', 'refund_return_label_drop_off'], true) => $order->lookupUrl($locale),
            default => $order->statusUrl($locale),
        };
    }

    private function hasLine(string $part): bool
    {
        return trans()->has("customer_mail.messages.{$this->messageKey}.{$part}");
    }

    private function line(string $part): string
    {
        return __("customer_mail.messages.{$this->messageKey}.{$part}", ['order' => $this->orderNumber, 'ref' => (string) $this->reference, 'courier' => (string) $this->courier]);
    }
}
