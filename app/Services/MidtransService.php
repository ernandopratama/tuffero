<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\WebhookRejection;
use App\Notifications\StaffEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Midtrans Snap (D-015, BR-11). Server key hanya di server; status lunas hanya dari notifikasi yang lolos verifikasi.
 * Metode bayar diatur config services.midtrans.enabled_payments: bawaan QRIS, virtual account, dan kartu; `MIDTRANS_ENABLED_PAYMENTS=all` mengikuti dashboard Midtrans (D-191).
 */
class MidtransService
{
    /** Metode bawaan jendela bayar (keputusan pemilik 2026-11-07): QRIS, virtual account, dan kartu. */
    public const DEFAULT_PAYMENT_METHODS = ['gopay', 'shopeepay', 'other_qris', 'bca_va', 'bni_va', 'bri_va', 'permata_va', 'echannel', 'cimb_va', 'other_va', 'credit_card'];

    /** Awal pesan kegagalan refund yang hasilnya belum tentu: dana bisa saja sudah keluar (D-281). */
    public const UNCERTAIN = 'Hasil belum pasti';

    public function __construct(private OrderStatusService $status, private StaffNotifier $notifier) {}

    public function enabled(): bool
    {
        return filled(config('services.midtrans.server_key')) && filled(config('services.midtrans.client_key'));
    }

    public function snapJsUrl(): string
    {
        return config('services.midtrans.is_production')
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js';
    }

    /**
     * Token Snap untuk pesanan yang masih menunggu bayar. Total diambil dari database, tidak dari browser.
     */
    public function snapToken(Order $order): string
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Midtrans is not configured.');
        }

        // Kunci baris: dua klik bersamaan tidak boleh membuat dua transaksi dengan order_id yang sama.
        return DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            $minutes = (int) floor(now()->diffInSeconds($locked->expires_at, false) / 60);

            // Pembatalan yang menunggu gateway (cancel_requested_at): jangan buka pembayaran baru.
            if ($locked->status !== Order::PENDING_PAYMENT || $minutes < 1 || $locked->cancel_requested_at !== null) {
                throw ValidationException::withMessages(['order' => 'not_payable']);
            }

            // Pembayaran yang sudah dibuat di gateway lain tidak boleh dibuat ulang di sini (D-169).
            if ($locked->payment_gateway && $locked->payment_gateway !== 'midtrans') {
                throw new RuntimeException('Order payment belongs to another gateway.');
            }

            if ($locked->snap_token) {
                return $locked->snap_token;
            }

            $response = Http::withBasicAuth((string) config('services.midtrans.server_key'), '')
                ->acceptJson()
                ->timeout(15)
                ->post($this->snapApiUrl(), [
                    'transaction_details' => ['order_id' => $locked->midtransOrderId(), 'gross_amount' => $locked->total],
                    // Rincian item sengaja tidak dikirim: diskon voucher dan ongkir harus dijumlahkan persis sama dengan gross_amount.
                    // Email tamu opsional: kunci dibuang bila kosong supaya Midtrans tidak menolak format email.
                    'customer_details' => array_filter([
                        'first_name' => $locked->customer_name,
                        'email' => $locked->customer_email,
                        'phone' => $locked->customer_phone,
                    ]),
                    // Batas bayar Midtrans sama dengan batas pesanan, supaya pembayaran tidak bisa selesai setelah stok dilepas.
                    'expiry' => ['start_time' => now()->format('Y-m-d H:i:s O'), 'unit' => 'minute', 'duration' => $minutes],
                    ...(config('services.midtrans.enabled_payments') ? ['enabled_payments' => config('services.midtrans.enabled_payments')] : []),
                ]);

            $token = $response->json('token');

            if (! $response->successful() || ! is_string($token)) {
                Log::warning('Midtrans Snap token request failed', ['order' => $locked->order_number, 'status' => $response->status()]);

                throw new RuntimeException('Midtrans Snap token request failed.');
            }

            $locked->forceFill(['snap_token' => $token, 'payment_gateway' => 'midtrans'])->save();

            return $token;
        });
    }

    /**
     * Notifikasi HTTP Midtrans. Mengembalikan false bila tanda tangan atau isinya tidak cocok.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleNotification(array $payload, bool $fromWebhook = true): bool
    {
        // Penolakan hanya dicatat untuk webhook sungguhan; hasil API Status (syncStatus) datang dari permintaan pembeli, bukan dari Midtrans.
        $reject = function (string $reason) use ($fromWebhook): bool {
            if ($fromWebhook) {
                WebhookRejection::record('midtrans', $reason);
            }

            return false;
        };

        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key', 'transaction_id', 'transaction_status'] as $field) {
            if (! is_string($payload[$field] ?? null) || $payload[$field] === '') {
                return $reject('invalid_payload');
            }
        }

        $expected = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].config('services.midtrans.server_key'));

        if (! $this->enabled() || ! hash_equals($expected, $payload['signature_key'])) {
            Log::warning('Midtrans notification with invalid signature', ['order_id' => $payload['order_id']]);

            return $reject('invalid_signature');
        }

        // Ganti metode bayar mengirim nomor pesanan berakhiran -2, -3, dst. (Order::midtransOrderId).
        $order = Order::where('order_number', preg_replace('/-\d{1,2}$/', '', (string) $payload['order_id']))->first();
        $amount = $payload['gross_amount'];

        if (! $order || ! is_numeric($amount) || (float) $amount !== (float) $order->total) {
            Log::warning('Midtrans notification does not match an order', ['order_id' => $payload['order_id']]);

            return $reject('order_mismatch');
        }

        try {
            DB::transaction(function () use ($order, $payload) {
                PaymentEvent::create([
                    'order_id' => $order->id,
                    'transaction_id' => $payload['transaction_id'],
                    'transaction_status' => $payload['transaction_status'],
                    'fraud_status' => $payload['fraud_status'] ?? null,
                    'payment_type' => $payload['payment_type'] ?? null,
                    'gross_amount' => $order->total,
                    'payload' => collect($payload)->except('signature_key')->all(),
                ]);

                if ($this->isPaid($payload)) {
                    $this->settle($order, $payload);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Notifikasi ulang untuk status yang sama: sudah diproses.
        }

        return true;
    }

    /**
     * Status lain (pending, deny, cancel, expire, refund) hanya dicatat. Kedaluwarsa diurus OrderExpiryService,
     * refund dilakukan manual (BUSINESS_RULES), dan pelanggan masih bisa mencoba metode lain setelah deny.
     *
     * @param  array<string, mixed>  $payload
     */
    private function isPaid(array $payload): bool
    {
        return $payload['transaction_status'] === 'settlement'
            || ($payload['transaction_status'] === 'capture' && ($payload['fraud_status'] ?? 'accept') === 'accept');
    }

    /** @param  array<string, mixed>  $payload */
    private function settle(Order $order, array $payload): void
    {
        $result = $this->status->markPaid($order);

        // Sejak ada ganti metode (D-255) satu pesanan bisa punya beberapa transaksi: yang kedua dibayar = dana dobel, bukan pelunasan.
        if (PaymentEvent::where('order_id', $order->id)->where('transaction_id', '!=', $payload['transaction_id'])
            ->whereIn('transaction_status', ['settlement', 'capture'])
            ->where(fn ($query) => $query->whereNull('fraud_status')->orWhere('fraud_status', 'accept'))->exists()) {
            $this->notifier->toRoles(['store-admin'], new StaffEvent('payment_late', 'order', $result->order_number, "Pesanan {$result->order_number} dibayar dua kali (transaksi {$payload['order_id']}). Cek dashboard Midtrans; kelebihannya perlu refund manual.", $result->customer_name));

            return;
        }

        // Refund memakai midtransOrderId(), jadi percobaan yang tercatat harus percobaan yang dibayar.
        $attempt = preg_match('/-(\d{1,2})$/', $payload['order_id'], $suffix) ? (int) $suffix[1] - 1 : 0;
        if ($result->payment_attempt !== $attempt) {
            $result->forceFill(['payment_attempt' => $attempt])->save();
        }

        // Uang masuk tetapi pesanan sudah ditutup: status tidak diubah, admin mengembalikan dana secara manual.
        if (in_array($result->status, [Order::EXPIRED, Order::CANCELLED], true)) {
            $this->notifier->toRoles(['store-admin'], new StaffEvent('payment_late', 'order', $result->order_number, "Pembayaran masuk untuk pesanan {$result->order_number} yang sudah ditutup. Perlu refund manual.", $result->customer_name));
        }
    }

    /**
     * Tanya status transaksi langsung ke Midtrans (API Status) dan proses hasilnya lewat jalur yang sama dengan notifikasi:
     * tanda tangan, ID pesanan, dan jumlah diverifikasi, dan hanya status settlement/capture yang melunasi (BR-11).
     * Dipakai tombol "Saya sudah membayar" dan pemeriksaan berkala, untuk notifikasi yang terlambat atau tak terjangkau (mis. server lokal).
     * Mengembalikan false bila tidak ada transaksi di Midtrans, galat jaringan, atau cooldown 5 detik per pesanan masih berlaku.
     */
    public function syncStatus(Order $order): bool
    {
        if (! $this->enabled() || $order->status !== Order::PENDING_PAYMENT || ! $order->snap_token) {
            return false;
        }

        if (! Cache::add("midtrans:sync:{$order->id}", 1, 5)) {
            return false;
        }

        try {
            $response = Http::withBasicAuth((string) config('services.midtrans.server_key'), '')
                ->acceptJson()
                ->timeout(10)
                ->connectTimeout(5)
                ->get($this->statusApiUrl($order->midtransOrderId()));
        } catch (Throwable $e) {
            Log::warning('Midtrans status request failed', ['order' => $order->order_number, 'error' => $e->getMessage()]);

            return false;
        }

        // 404 berarti pembeli belum memilih metode bayar, jadi belum ada transaksi: bukan galat.
        if (! $response->successful() || ! is_array($response->json())) {
            return false;
        }

        return $this->handleNotification($response->json(), false);
    }

    /**
     * Ditanyakan sebelum pesanan kedaluwarsa. Arti hasilnya sama dengan DokuService::expiryState.
     *
     * @return 'paid'|'closed'|'unknown'
     */
    public function expiryState(Order $order): string
    {
        if (! $this->enabled()) {
            return 'unknown';
        }

        try {
            $response = Http::withBasicAuth((string) config('services.midtrans.server_key'), '')
                ->acceptJson()->timeout(10)->connectTimeout(5)
                ->get($this->statusApiUrl($order->midtransOrderId()));
        } catch (Throwable $e) {
            Log::warning('Midtrans status request failed', ['order' => $order->order_number, 'error' => $e->getMessage()]);

            return 'unknown';
        }

        $payload = $response->json();
        // Midtrans kadang menaruh kode di isi jawaban dengan HTTP 200.
        $code = (int) (data_get($payload, 'status_code') ?? $response->status());

        // Pembeli belum memilih metode bayar, jadi belum ada transaksi.
        if ($code === 404) {
            return 'closed';
        }

        if (! $response->successful() || ! is_array($payload)) {
            return 'unknown';
        }

        $status = $payload['transaction_status'] ?? null;

        if (in_array($status, ['pending', 'expire', 'cancel', 'deny', 'failure'], true)) {
            return 'closed';
        }

        $paid = in_array($status, ['settlement', 'capture'], true) && $this->isPaid($payload);

        return $paid && $this->handleNotification($payload, false) ? 'paid' : 'unknown';
    }

    /**
     * Menutup transaksi Midtrans yang masih terbuka, saat pelanggan membatalkan pesanan yang belum dibayar (D-138) atau mengganti
     * metode bayar, supaya kode bayar lama tidak bisa dibayar lagi. Hasil: `none` (belum ada transaksi), `cancelled` (ditutup atau
     * sudah tertutup), `paid` (sudah dibayar: jangan ditutup). Midtrans tak terjangkau atau transaksi tetap terbuka = ValidationException
     * `gateway_unreachable`. Dipanggil di dalam kunci baris pesanan.
     *
     * Memakai Expire API, bukan Cancel API: di sandbox (22 Des 2026) cancel menjawab 500 untuk QRIS, GoPay, dan VA yang pending,
     * sedangkan expire menjawab 407. Status ditanyakan dulu supaya transaksi yang sudah lunas tidak disentuh.
     */
    public function cancelTransaction(Order $order): string
    {
        if (! $this->enabled() || blank($order->snap_token)) {
            return 'none';
        }

        $request = fn () => Http::withBasicAuth((string) config('services.midtrans.server_key'), '')->acceptJson()->timeout(15)->connectTimeout(5);
        $state = function () use ($request, $order): ?string {
            $response = $request()->get($this->statusApiUrl($order->midtransOrderId()));
            // Core API membawa hasil di `status_code` pada isi jawaban, bukan hanya di status HTTP.
            if ((int) ($response->json('status_code') ?? $response->status()) === 404) {
                return 'none';
            }

            return match ($response->json('transaction_status')) {
                'settlement', 'capture' => 'paid',
                'cancel', 'expire', 'deny', 'failure' => 'cancelled',
                'pending' => 'pending',
                default => null,
            };
        };

        try {
            $before = $state();

            if ($before !== 'pending') {
                $after = $before;
            } else {
                $code = (int) (($expire = $request()->post($this->orderApiUrl($order->midtransOrderId(), 'expire')))->json('status_code') ?? $expire->status());
                // 407 = berhasil kedaluwarsa. Selain itu tanya lagi: bisa saja baru dibayar.
                $after = in_array($code, [200, 407], true) ? 'cancelled' : $state();
            }
        } catch (Throwable $e) {
            Log::warning('Midtrans close request failed', ['order' => $order->order_number, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages(['order' => 'gateway_unreachable']);
        }

        if (in_array($after, ['none', 'cancelled', 'paid'], true)) {
            return $after;
        }

        Log::warning('Midtrans transaction still open', ['order' => $order->order_number, 'state' => $after, 'expire_code' => $code ?? null]);

        throw ValidationException::withMessages(['order' => 'gateway_unreachable']);
    }

    /**
     * Ganti metode bayar: transaksi lama ditutup lewat Expire API, lalu token Snap dikosongkan supaya Bayar membuat transaksi baru
     * untuk pesanan yang sama dengan order_id Midtrans berakhiran percobaan (TF2612-000001-2). Stok, voucher, dan ongkir tetap.
     */
    public function resetTransaction(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! $locked->canChangePaymentMethod()) {
                throw ValidationException::withMessages(['order' => 'not_payable']);
            }

            $closed = $this->cancelTransaction($locked);

            if ($closed === 'paid') {
                throw ValidationException::withMessages(['order' => 'already_paid']);
            }

            // Belum memilih metode: token lama masih hidup dan masih menampilkan semua metode. Token kedua akan membuka peluang bayar dobel.
            if ($closed === 'none') {
                return;
            }

            // Snap menolak order_id yang pernah punya token ("has already been taken"), jadi percobaan berikutnya memakai akhiran baru.
            $locked->forceFill(['snap_token' => null, 'payment_attempt' => $locked->payment_attempt + 1])->save();
            AuditLog::record('order.payment_method_reset', $locked, ['order' => $locked->order_number]);
        });
    }

    /**
     * Mengembalikan dana pesanan terbayar (D-138 tahap 4). Kartu berstatus capture dibatalkan (void; limit kartu kembali maksimal H+1
     * hari kerja), selebihnya Refund API penuh sebesar total pesanan dari database. `refund_key` tetap per pengajuan supaya percobaan
     * ulang tidak mengembalikan dua kali. Hasil dibaca dari `status_code` di isi jawaban, bukan hanya status HTTP. Bila gagal, status
     * transaksi dicek dulu ke Midtrans supaya dana yang sebenarnya sudah kembali tidak dikirim lagi secara manual.
     *
     * @return array{ok: bool, via: string, message: string}
     */
    public function reverse(Order $order, string $refundKey, string $reason, bool $void, ?int $amount = null): array
    {
        // Tanpa jumlah = seluruh pesanan (pembatalan). Dengan jumlah = refund per barang (D-246), yang hasilnya boleh `partial_refund`.
        $partial = $amount !== null;
        if (! $this->enabled()) {
            return ['ok' => false, 'via' => 'none', 'message' => 'Midtrans belum dikonfigurasi.'];
        }

        $request = fn () => Http::withBasicAuth((string) config('services.midtrans.server_key'), '')->acceptJson()->timeout(15)->connectTimeout(5);
        $code = fn ($response) => (int) ($response->json('status_code') ?? $response->status());

        $failed = function (string $via, ?Response $response) use ($order, $refundKey, $amount, $void, $code): array {
            $recorded = $this->refundRecord($order, $refundKey, $amount, $void)['returned'];

            if ($recorded === true) {
                return ['ok' => true, 'via' => $via, 'message' => ''];
            }

            // Ditolak dengan jelas = dana belum keluar. Tanpa jawaban, 406 (kunci sudah pernah dipakai), jawaban 200 yang tidak sesuai, atau
            // galat server yang tidak bisa dicek statusnya = belum tentu, jadi staf harus melihat dashboard Midtrans dulu.
            $answered = $response?->json('status_code') !== null;
            $rejected = $answered && ! in_array($code($response), [200, 201, 406], true) && ($code($response) < 500 || $recorded === false);
            $reason = (string) ($response?->json('status_message') ?? ($response ? 'Midtrans menolak permintaan' : 'Midtrans tidak dapat dihubungi'));

            return ['ok' => false, 'via' => $via, 'message' => $rejected
                ? mb_substr($reason, 0, 190)
                : self::UNCERTAIN.', cek transaksi ini di dashboard Midtrans sebelum transfer manual ('.mb_substr($reason, 0, 90).')'];
        };

        $via = $void ? 'cancel' : 'refund';

        try {
            if ($void) {
                $response = $request()->post($this->orderApiUrl($order->midtransOrderId(), 'cancel'));

                if (in_array($code($response), [200, 201], true)) {
                    return ['ok' => true, 'via' => 'cancel', 'message' => ''];
                }

                // 412: kartu sudah settlement sementara itu, jadi lanjut ke refund. Selain itu gagal.
                if ($code($response) !== 412) {
                    return $failed('cancel', $response);
                }

                $via = 'refund';
            }

            $response = $request()->post($this->orderApiUrl($order->midtransOrderId(), 'refund'), [
                'refund_key' => $refundKey,
                'amount' => $amount ?? (int) $order->total,
                'reason' => mb_substr($reason, 0, 255),
            ]);
        } catch (Throwable $e) {
            Log::warning('Midtrans refund request failed', ['order' => $order->order_number, 'error' => $e->getMessage()]);

            return $failed($via, null);
        }

        // Sukses = 200 dan (bila disebut) status `refund` penuh; untuk pembatalan `partial_refund` berarti jumlahnya tidak penuh dan
        // bukan yang diminta. Refund per barang memang sebagian, jadi `partial_refund` (atau `refund` bila totalnya genap) diterima.
        $accepted = $partial ? [null, 'refund', 'partial_refund'] : [null, 'refund'];
        if (in_array($code($response), [200, 201], true) && in_array($response->json('transaction_status'), $accepted, true)) {
            return ['ok' => true, 'via' => 'refund', 'message' => ''];
        }

        return $failed('refund', $response);
    }

    /**
     * Ditanyakan ke API Status setelah permintaan pengembalian dana gagal (jawaban bisa hilang di jalan padahal dananya sudah keluar)
     * dan lewat tombol "Cek status" staf (D-290). Hanya membaca, tidak pernah mengirim refund.
     * Refund per barang dicocokkan dengan `refund_key` dan jumlahnya; pembatalan cukup status `refund` penuh atau `cancel` (void).
     *
     * @return array{returned: bool|null, status: string|null} `returned` null = tidak bisa dipastikan; `status` = status transaksi di Midtrans
     */
    public function refundRecord(Order $order, string $refundKey, ?int $amount, bool $void): array
    {
        try {
            $response = Http::withBasicAuth((string) config('services.midtrans.server_key'), '')->acceptJson()->timeout(10)->connectTimeout(5)
                ->get($this->statusApiUrl($order->midtransOrderId()));
        } catch (Throwable $e) {
            Log::warning('Midtrans refund status check failed', ['order' => $order->order_number, 'error' => $e->getMessage()]);

            return ['returned' => null, 'status' => null];
        }

        $status = $response->json('transaction_status');

        if (! $response->successful() || ! is_string($status)) {
            return ['returned' => null, 'status' => null];
        }

        $returned = $amount === null
            ? $status === 'refund' || ($void && $status === 'cancel')
            : in_array($status, ['refund', 'partial_refund'], true) && collect($response->json('refunds'))
                ->contains(fn ($refund) => ($refund['refund_key'] ?? null) === $refundKey && (int) ($refund['refund_amount'] ?? 0) === $amount);

        return ['returned' => $returned, 'status' => mb_substr($status, 0, 30)];
    }

    private function orderApiUrl(string $orderNumber, string $action): string
    {
        return (config('services.midtrans.is_production') ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com').'/v2/'.rawurlencode($orderNumber).'/'.$action;
    }

    public function statusApiUrl(string $orderNumber): string
    {
        return (config('services.midtrans.is_production') ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com').'/v2/'.rawurlencode($orderNumber).'/status';
    }

    private function snapApiUrl(): string
    {
        return config('services.midtrans.is_production')
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
    }
}
