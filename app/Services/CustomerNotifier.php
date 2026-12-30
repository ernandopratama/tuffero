<?php

namespace App\Services;

use App\Jobs\SendAppPush;
use App\Mail\CustomerOrderUpdate;
use App\Models\AppDevice;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\OrderCancellationRequest as CancellationRequest;
use App\Models\Refund;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pesan otomatis ke pelanggan saat pesanan dibatalkan, disetujui setelah menunggu persetujuan, refund berubah status, atau nomor resi
 * tersedia. Isi hanya nomor pesanan, nomor pengajuan, resi, atau batas bayar, kurir, status, dan langkah berikutnya: tanpa alamat,
 * data kartu, token, atau alasan yang ditulis staf.
 *
 * - Dikirim setelah transaksi pemanggil commit (transaksi yang dibatalkan tidak mengirim apa pun).
 * - Galat pengiriman ditangkap dan dicatat tanpa data pribadi; pembatalan, refund, atau pengiriman tetap berhasil.
 * - Satu pesan per kejadian: kunci unik `customer_notifications (event_key, channel)`, dan kejadian yang sudah tercatat di
 *   saluran mana pun tidak dikirim lagi.
 * - Saluran (lihat viaWhatsApp()): member lewat email untuk semua pesan; tamu hanya pesan di GUEST_MESSAGES. Tamu yang
 *   nomornya lolos OTP (orders.customer_phone_verified_at) lewat WhatsApp saja (D-160), tanpa email pengganti bila WhatsApp
 *   belum siap. Tamu tanpa OTP (D-208) juga lewat WhatsApp ke nomor isian (D-232), dengan email isian checkout sebagai pengganti
 *   bila WhatsApp belum siap. Pesan tamu lainnya (hasil pembatalan, dana kembali,
 *   keputusan refund) dikabarkan CS secara manual lewat templat balasan, dan CS menandainya (audit `customer.informed_manually`).
 * - Email lewat antrean; statusnya mengikuti hasil sebenarnya (`sent` saat server email menerima, `failed` setelah semua percobaan).
 * - CS yang memegang izin `emails.send` bisa mengirim ulang email lewat `resend` (tercatat di audit log).
 */
class CustomerNotifier
{
    public function __construct(private CustomerWhatsApp $whatsapp) {}

    /** Pembayaran dikonfirmasi gateway (D-271): hanya tamu, supaya memegang nomor pesanannya. Referensinya total yang dibayar. */
    public function paid(Order $order): void
    {
        if ($order->user_id === null) {
            $this->send($order, "order:{$order->order_number}:paid", 'order_paid', 'Rp'.number_format((int) $order->total, 0, ',', '.'));
        }
    }

    /**
     * Pesanan Dikirim dan nomor resi sudah ada (D-271: bukan lagi saat resi dibuat). Satu pesan per pesanan: kuncinya tanpa nomor resi,
     * jadi koreksi resi atau pemicu yang berulang (webhook, Tandai Dikirim) tidak mengirim lagi. Tanpa resi: tidak dikirim, menunggu resi tersedia.
     */
    public function shipped(Order $order, ?string $waybill): void
    {
        if (blank($waybill) || $order->status !== Order::SHIPPED) {
            return;
        }

        $this->send($order, "order:{$order->order_number}:shipped", 'order_shipped', $waybill);
    }

    /** Pesanan Selesai: ajakan menilai produk. Tamu lewat tautan bertanda tangan (D-264), member lewat email ke Penilaian Saya (D-271). */
    public function delivered(Order $order): void
    {
        $this->send($order, "order:{$order->order_number}:delivered", $order->user_id === null ? 'order_delivered' : 'order_delivered_member');
    }

    /**
     * Pesanan yang menunggu persetujuan (D-132) disetujui Admin Toko dan sekarang bisa dibayar (D-159). Referensinya batas bayar
     * (WIB), karena batas setelah disetujui singkat (`checkout.reservation_minutes`). Penolakan tidak dikirim otomatis.
     */
    public function orderApproved(Order $order): void
    {
        $deadline = $order->expires_at?->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB';

        $this->send($order, "order:{$order->order_number}:approved", 'order_approved', $deadline);
    }

    /**
     * Pengingat memberi ulasan (12 Des 2026): lewat email saja, untuk member dan tamu yang punya email sah, sekali per pesanan
     * (kunci unik event_key + channel). Tamu tanpa email tidak diingatkan; WhatsApp tidak dipakai untuk pesan ini.
     *
     * @return bool true bila email masuk antrean
     */
    public function reviewReminder(Order $order): bool
    {
        if (filter_var((string) $order->customer_email, FILTER_VALIDATE_EMAIL) === false || ! rescue(fn () => ConnectionChannels::email(), true, report: false)) {
            return false;
        }

        $message = $order->user_id !== null ? 'review_reminder_member' : 'review_reminder';
        $key = "order:{$order->order_number}:review_reminder";

        if (CustomerNotification::where('event_key', $key)->exists()) {
            return false;
        }

        $this->deliver('mail', $order, $key, $message, null, fn (CustomerNotification $n) => $this->mail($n, $order));

        return CustomerNotification::where('event_key', $key)->whereIn('status', [CustomerNotification::QUEUED, CustomerNotification::SENT])->exists();
    }

    /** Pelanggan membatalkan sendiri pesanan yang belum dibayar (D-138). */
    public function orderCancelled(Order $order): void
    {
        $this->send($order, "order:{$order->order_number}:cancelled", 'cancelled_unpaid');
    }

    /** Dana yang masuk setelah pesanan ditutup sudah dikembalikan Admin Toko (D-098). */
    public function latePaymentRefunded(Order $order): void
    {
        $this->send($order, "order:{$order->order_number}:late_refunded", 'late_payment_refunded');
    }

    /** @param  'submitted'|'approved'|'rejected'|'refunded'  $stage */
    public function cancellation(CancellationRequest $request, string $stage): void
    {
        $order = $request->order;
        $message = match ($stage) {
            'approved' => $order->payment_status === 'refund_pending' ? 'cancellation_refund_pending' : 'cancellation_approved',
            default => "cancellation_{$stage}",
        };

        $this->send($order, "cancellation:{$request->request_number}:{$stage}", $message, $request->request_number);
    }

    /**
     * Laporan masalah yang dicatat CS (D-282, D-292), tanpa nomor laporan: pelanggan cukup memakai nomor pesanan. Form bisa dibuka lebih dari sekali, jadi kunci `opened` memuat waktu bukanya.
     *
     * @param  'opened'|'closed'  $stage
     */
    public function complaint(Complaint $complaint, string $stage): void
    {
        $this->send($complaint->order, "complaint:{$complaint->complaint_number}:{$stage}".($stage === 'opened' ? ":{$complaint->opened_at?->timestamp}" : ''), "complaint_{$stage}");
    }

    /**
     * @param  'submitted'|'approved'|'rejected'|'refunded'|'evidence_insufficient'|'return_label'|'send_back'|'send_reminder'  $stage
     * @param  int|null  $sequence  untuk kejadian yang bisa berulang (video kurang lengkap, resi retur baru): urutan ke berapa
     */
    public function refund(Refund $refund, string $stage, ?int $sequence = null): void
    {
        $message = $stage === 'refunded' ? 'refund_paid_'.($refund->refund_method ?: 'manual_transfer') : "refund_{$stage}";
        // D-251: Retur & Tukar memakai teks retur bila ada (resi retur sudah netral); kunci kejadian tetap sama, jadi tidak terkirim dua kali.
        if ($refund->customer_choice !== 'refund' && trans()->has('customer_mail.messages.return_'.$stage, 'id')) {
            $message = 'return_'.$stage;
        }

        $this->chatUpdate($refund, $message, $sequence);
        $this->send($refund->order, "refund:{$refund->refund_number}:{$stage}".($sequence ? ":{$sequence}" : ''), $message, $refund->refund_number);
    }

    /**
     * Kabar yang sama di chat pesanan ini yang masih berjalan (D-293), juga untuk tamu. Bukan balasan CS, jadi tanda belum dibalas tetap.
     * Resi yang terbit sebelum pengajuan diputuskan (D-294) menggantikan kartu "diterima", jadi pelanggan melihat satu kartu saja.
     */
    private function chatUpdate(Refund $refund, string $message, ?int $sequence): void
    {
        // Setelah commit, supaya chat tidak dikunci selagi pesanan terkunci.
        DB::afterCommit(fn () => rescue(fn () => DB::transaction(function () use ($refund, $message, $sequence) {
            $chat = SupportChat::where('order_id', $refund->order_id)->where('status', SupportChat::OPEN)->latest('id')->lockForUpdate()->first();

            if (! $chat) {
                return;
            }

            $number = $refund->refund_number;
            $cards = fn (array $bodies) => $chat->messages()->where('type', SupportChatMessage::REFUND_UPDATE)->whereIn('body', $bodies);
            $body = "{$number} {$message}".($sequence ? " {$sequence}" : '');

            // Biteship mengabari resi yang sama berkali-kali selama menunggu kurir.
            if ($sequence && ($cards([$body])->exists() || ($message === 'refund_return_label' && $chat->messages()->where('body', 'like', "{$number} ".SupportChatMessage::SUBMITTED_LABEL." {$sequence} %")->exists()))) {
                return;
            }

            if ($message === 'refund_return_label' && $refund->isOpen() && $received = $cards(["{$number} refund_submitted", "{$number} return_submitted"])->first()) {
                $body = "{$number} ".SupportChatMessage::SUBMITTED_LABEL." {$sequence} {$received->id}";
                $received->delete();
            }

            $chat->messages()->create(['sender' => SupportChatMessage::SYSTEM, 'type' => SupportChatMessage::REFUND_UPDATE, 'body' => $body]);
            $chat->update(['last_message_at' => now()]);
        })));
    }

    /**
     * Kirim ulang email oleh staf. Sengaja melewati pencegah pesan ganda: CS yang memutuskan (misalnya pelanggan mengaku belum menerima).
     *
     * @throws ValidationException bila bukan email, belum boleh dikirim ulang, atau pelanggan tidak punya email sah
     */
    public function resend(CustomerNotification $notification, User $actor): void
    {
        if (! $notification->canResend()) {
            throw ValidationException::withMessages(['notification' => 'Pesan ini belum bisa dikirim ulang.']);
        }

        $order = $notification->order;
        CustomerNotification::whereKey($notification->id)->update(['status' => CustomerNotification::PENDING, 'error' => null]);

        $status = $this->mail($notification, $order);
        $this->settle($notification, $status);

        if ($status === CustomerNotification::SKIPPED) {
            throw ValidationException::withMessages(['notification' => 'Pelanggan tidak punya alamat email yang sah.']);
        }

        AuditLog::record('customer_notification.resent', $order, ['event' => $notification->event_key, 'message' => $notification->message], $actor->id);
    }

    /** Satu-satunya pesan otomatis ke tamu (D-160, D-208, resi retur D-239, pesanan sampai D-264, batas kirim balik D-270, pembayaran diterima D-271, laporan ke CS D-282). Selain ini hanya member; tamu dikabari CS secara manual. */
    private const GUEST_MESSAGES = ['order_paid', 'order_approved', 'order_shipped', 'cancellation_submitted', 'complaint_submitted', 'complaint_opened', 'complaint_closed', 'refund_submitted', 'return_submitted', 'refund_return_label', 'refund_send_back', 'refund_send_reminder', 'order_delivered'];

    private function send(Order $order, string $key, string $message, ?string $reference = null): void
    {
        if ($order->user_id === null && ! in_array($message, self::GUEST_MESSAGES, true)) {
            return;
        }

        DB::afterCommit(function () use ($order, $key, $message, $reference) {
            // Kejadian yang sudah tercatat di saluran mana pun tidak dikirim lagi (saklar WhatsApp bisa berubah di antara dua pemicu).
            if (rescue(fn () => CustomerNotification::where('event_key', $key)->exists(), false, report: false)) {
                return;
            }

            $this->push($order, $key, $message, $reference);

            if (rescue(fn () => $this->viaWhatsApp($order, $message), false, report: false)) {
                $this->deliver('whatsapp', $order, $key, $message, $reference, fn (CustomerNotification $n) => $this->whatsapp->send($n));
            } elseif (($order->user_id !== null || $order->customer_phone_verified_at === null) && rescue(fn () => ConnectionChannels::email(), true, report: false)) {
                // Member, atau tamu tanpa OTP (D-208). Tamu terverifikasi WhatsApp saja (D-160): bila WhatsApp belum siap, tidak ada pesan.
                $this->deliver('mail', $order, $key, $message, $reference, fn (CustomerNotification $n) => $this->mail($n, $order));
            }
        });
    }

    /**
     * Push aplikasi toko (D-224): tambahan untuk member yang memasang aplikasi, tidak menggantikan WhatsApp atau email, dan tidak
     * diatur master koneksi D-158 (saklarnya `push.store_enabled`). Sekali per kejadian; tamu tidak menerima push.
     */
    private function push(Order $order, string $key, string $message, ?string $reference): void
    {
        rescue(function () use ($order, $key, $message, $reference) {
            if ($order->user_id !== null && AppDevice::where('user_id', $order->user_id)->exists() && Cache::add("app-push:{$key}", true, now()->addDays(30))) {
                SendAppPush::dispatch($order->user_id, $message, ['order' => $order->order_number, 'ref' => (string) $reference]);
            }
        }, report: false);
    }

    /**
     * Aturan saluran: semua tamu lewat WhatsApp bila WhatsApp siap (master koneksi, template pesan ini, kunci Meta), baik nomornya
     * lolos OTP (D-160) maupun tidak (D-232, keputusan pemilik 16 Des 2026; risiko salah ketik nomor diterima). Member selalu email.
     */
    private function viaWhatsApp(Order $order, string $message): bool
    {
        return $order->user_id === null && $this->whatsapp->ready($message);
    }

    /** @param  callable(CustomerNotification): string  $send  mengembalikan `queued` atau `skipped` */
    private function deliver(string $channel, Order $order, string $key, string $message, ?string $reference, callable $send): void
    {
        try {
            $claimed = DB::table('customer_notifications')->insertOrIgnore([
                'public_id' => strtolower((string) Str::ulid()), 'order_id' => $order->id, 'event_key' => $key, 'channel' => $channel,
                'message' => $message, 'reference' => $reference, 'status' => CustomerNotification::PENDING, 'created_at' => now(), 'updated_at' => now(),
            ]);

            if ($claimed === 0) {
                return; // Kejadian ini sudah pernah dikirim lewat saluran ini.
            }

            $notification = CustomerNotification::where('event_key', $key)->where('channel', $channel)->firstOrFail();
            $this->settle($notification, $send($notification));
        } catch (Throwable $e) {
            // Tanpa pesan galat: bisa memuat alamat email atau nomor penerima.
            Log::warning('Customer notification failed', ['event' => $key, 'channel' => $channel, 'error' => $e::class]);
            rescue(fn () => CustomerNotification::where('event_key', $key)->where('channel', $channel)->update(['status' => CustomerNotification::FAILED, 'error' => mb_substr(class_basename($e), 0, 60)]), report: false);
        }
    }

    /**
     * Dengan antrean `sync` email sudah terkirim (`sent`) sebelum baris ini sampai di sini; status hanya diubah bila masih `pending`.
     */
    private function settle(CustomerNotification $notification, string $status): void
    {
        CustomerNotification::whereKey($notification->id)->where('status', CustomerNotification::PENDING)->update(['status' => $status]);
    }

    private function mail(CustomerNotification $notification, Order $order): string
    {
        $email = (string) $order->customer_email;

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            Log::info('Customer notification skipped: no valid email', ['order' => $order->order_number]);

            return CustomerNotification::SKIPPED;
        }

        Mail::to($email)->locale(self::locale($order))->queue(new CustomerOrderUpdate($notification->message, $order->order_number, $notification->reference, $notification->id, self::courier($order)));

        return CustomerNotification::QUEUED;
    }

    public static function locale(Order $order): string
    {
        return in_array($order->locale, ['id', 'en'], true) ? $order->locale : 'id';
    }

    /** Nama kurir untuk pesan resi (J&T, SiCepat); kode lain apa adanya dalam huruf besar. */
    public static function courier(Order $order): string
    {
        $code = (string) $order->shipping_courier;

        return (string) (trans('customer_mail.couriers')[$code] ?? strtoupper($code));
    }
}
