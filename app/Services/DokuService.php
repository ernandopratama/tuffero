<?php

namespace App\Services;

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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * DOKU Checkout non-SNAP (D-169, BR-11). Secret key hanya di server; status lunas hanya dari notifikasi bertanda tangan
 * atau jawaban API Check Status. `payment_events.payment_type` memakai awalan `doku_`, sehingga refund otomatis dan tarif
 * Midtrans tidak pernah berlaku untuk pembayaran DOKU (refund DOKU manual).
 */
class DokuService
{
    /** Bawaan: QRIS, virtual account, dan kartu (D-116). Tiap metode harus aktif juga di akun DOKU. */
    public const DEFAULT_PAYMENT_METHODS = ['QRIS', 'VIRTUAL_ACCOUNT_BCA', 'VIRTUAL_ACCOUNT_BANK_MANDIRI', 'VIRTUAL_ACCOUNT_BRI', 'VIRTUAL_ACCOUNT_BNI', 'VIRTUAL_ACCOUNT_BANK_PERMATA', 'VIRTUAL_ACCOUNT_BANK_CIMB', 'CREDIT_CARD'];

    private const CHECKOUT_PATH = '/checkout/v1/payment';

    private const CANCEL_PATH = '/checkout/v3/cancellations';

    public function __construct(private OrderStatusService $status, private StaffNotifier $notifier) {}

    public function enabled(): bool
    {
        // Toko production tidak boleh memakai Sandbox: pembayaran simulasi akan melunasi pesanan tanpa uang masuk.
        return filled(config('services.doku.client_id')) && filled(config('services.doku.secret_key'))
            && (config('services.doku.is_production') || ! app()->environment('production'));
    }

    /**
     * Tanda tangan DOKU. `$body` = isi mentah persis yang dikirim atau diterima; null untuk GET (tanpa Digest).
     */
    public function signature(string $requestId, string $timestamp, string $target, ?string $body): string
    {
        $lines = [
            'Client-Id:'.config('services.doku.client_id'),
            'Request-Id:'.$requestId,
            'Request-Timestamp:'.$timestamp,
            'Request-Target:'.$target,
        ];

        if ($body !== null) {
            $lines[] = 'Digest:'.base64_encode(hash('sha256', $body, true));
        }

        return 'HMACSHA256='.base64_encode(hash_hmac('sha256', implode("\n", $lines), (string) config('services.doku.secret_key'), true));
    }

    /** Alamat halaman bayar untuk pesanan yang masih menunggu bayar. Total diambil dari database, tidak dari browser. */
    public function paymentUrl(Order $order): string
    {
        if (! $this->enabled()) {
            throw new RuntimeException('DOKU is not configured.');
        }

        // Kunci baris: dua klik bersamaan tidak boleh membuat dua pembayaran untuk satu nomor pesanan.
        return DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            $minutes = (int) floor(now()->diffInSeconds($locked->expires_at, false) / 60);

            if ($locked->status !== Order::PENDING_PAYMENT || $minutes < 1) {
                throw ValidationException::withMessages(['order' => 'not_payable']);
            }

            if (PaymentGateways::for($locked) !== 'doku' && ($locked->payment_gateway || $locked->snap_token)) {
                throw new RuntimeException('Order payment belongs to another gateway.');
            }

            if ($locked->payment_url) {
                return $locked->payment_url;
            }

            $requestId = (string) Str::uuid();
            $phone = preg_replace(['/\D/', '/^0/'], ['', '62'], (string) $locked->customer_phone);
            $methods = config('services.doku.payment_methods');

            try {
                $response = $this->send('post', self::CHECKOUT_PATH, [
                    'order' => ['amount' => (int) $locked->total, 'invoice_number' => $locked->order_number, 'currency' => 'IDR'],
                    // Batas bayar DOKU sama dengan batas pesanan, supaya pembayaran tidak bisa selesai setelah stok dilepas.
                    'payment' => ['payment_due_date' => $minutes, ...($methods ? ['payment_method_types' => $methods] : [])],
                    'customer' => array_filter([
                        'name' => trim(preg_replace('/[^\p{L}\p{N} .\-]/u', '', (string) $locked->customer_name)),
                        'email' => $locked->customer_email,
                        'phone' => substr($phone, 0, 16),
                    ]),
                ], $requestId);
            } catch (Throwable $e) {
                Log::warning('DOKU checkout request failed', ['order' => $locked->order_number, 'error' => $e->getMessage()]);

                throw new RuntimeException('DOKU checkout request failed.');
            }

            $url = $response->json('response.payment.url');

            // Hanya alamat https milik DOKU yang boleh dibuka di browser pembeli.
            if (! $response->successful() || ! is_string($url) || ! preg_match('#^https://([a-z0-9-]+\.)*doku\.com/#i', $url) || strlen($url) > 500) {
                // Hanya pesan galat DOKU (bukan isi permintaan), supaya penyebab penolakan bisa dilacak tanpa data pelanggan.
                Log::warning('DOKU checkout request rejected', ['order' => $locked->order_number, 'status' => $response->status(), 'errors' => mb_substr((string) json_encode($response->json('error_messages') ?? $response->json('error') ?? $response->json('message')), 0, 300)]);

                throw new RuntimeException('DOKU checkout request rejected.');
            }

            $locked->forceFill(['payment_gateway' => 'doku', 'payment_url' => $url, 'payment_request_id' => $requestId])->save();

            return $url;
        });
    }

    /**
     * Notifikasi HTTP DOKU. Mengembalikan false bila tanda tangan atau isinya tidak cocok.
     *
     * @param  array{client_id: ?string, request_id: ?string, timestamp: ?string, signature: ?string}  $headers
     */
    public function handleNotification(array $headers, string $target, string $body): bool
    {
        $reject = function (string $reason): bool {
            WebhookRejection::record('doku', $reason);

            return false;
        };

        if (! $this->enabled()
            || in_array(null, $headers, true)
            || ! hash_equals((string) config('services.doku.client_id'), $headers['client_id'])
            || ! hash_equals($this->signature($headers['request_id'], $headers['timestamp'], $target, $body), $headers['signature'])) {
            Log::warning('DOKU notification with invalid signature');

            return $reject('invalid_signature');
        }

        $payload = json_decode($body, true);

        if (! is_array($payload)) {
            return $reject('invalid_payload');
        }

        return match ($this->apply($payload)) {
            'ok' => true,
            'mismatch' => $reject('order_mismatch'),
            default => $reject('invalid_payload'),
        };
    }

    /**
     * Memproses isi yang SUDAH terbukti berasal dari DOKU (tanda tangan cocok, atau jawaban Check Status).
     *
     * @param  array<mixed>  $payload
     * @return 'ok'|'invalid'|'mismatch'
     */
    private function apply(array $payload): string
    {
        $number = data_get($payload, 'order.invoice_number');
        $amount = data_get($payload, 'order.amount');
        $status = data_get($payload, 'transaction.status');

        if (! is_string($number) || ! is_numeric($amount) || ! is_string($status) || ! preg_match('/^[A-Z_]{1,30}$/', $status)) {
            return 'invalid';
        }

        $order = Order::where('order_number', $number)->first();

        if (! $order || (float) $amount !== (float) $order->total) {
            Log::warning('DOKU notification does not match an order', ['order_id' => mb_substr($number, 0, 40)]);

            return 'mismatch';
        }

        try {
            DB::transaction(function () use ($order, $payload, $status) {
                PaymentEvent::create([
                    'order_id' => $order->id,
                    'transaction_id' => 'doku:'.$order->order_number,
                    // SUCCESS disimpan sebagai `settlement` supaya laporan dan antrean pembayaran terlambat membaca kedua gateway sama.
                    'transaction_status' => $status === 'SUCCESS' ? 'settlement' : strtolower($status),
                    'payment_type' => $this->paymentType((string) (data_get($payload, 'channel.id') ?? '')),
                    'gross_amount' => $order->total,
                    'payload' => $payload,
                ]);

                if ($status === 'SUCCESS') {
                    $result = $this->status->markPaid($order, 'doku_webhook');

                    // Uang masuk tetapi pesanan sudah ditutup: status tidak diubah, admin mengembalikan dana secara manual.
                    if (in_array($result->status, [Order::EXPIRED, Order::CANCELLED], true)) {
                        $this->notifier->toRoles(['store-admin'], new StaffEvent('payment_late', 'order', $result->order_number, "Pembayaran masuk untuk pesanan {$result->order_number} yang sudah ditutup. Perlu refund manual.", $result->customer_name));
                    }
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Notifikasi ulang untuk status yang sama: sudah diproses.
        }

        return 'ok';
    }

    private function paymentType(string $channel): ?string
    {
        return match (true) {
            $channel === '' => null,
            str_starts_with($channel, 'VIRTUAL_ACCOUNT') => 'doku_va',
            str_contains($channel, 'QRIS') => 'doku_qris',
            str_contains($channel, 'CREDIT_CARD') => 'doku_card',
            default => mb_substr('doku_'.strtolower($channel), 0, 40),
        };
    }

    /** Tanya status ke DOKU (API Check Status), untuk notifikasi yang terlambat atau tak terjangkau (mis. server lokal). */
    public function syncStatus(Order $order): bool
    {
        if (! $this->enabled() || $order->status !== Order::PENDING_PAYMENT || ! $order->payment_url) {
            return false;
        }

        if (! Cache::add("doku:sync:{$order->id}", 1, 10)) {
            return false;
        }

        $payload = $this->fetchStatus($order);

        return $payload !== null && $this->apply($payload) === 'ok';
    }

    /**
     * Ditanyakan sebelum pesanan kedaluwarsa (D-169), tanpa cooldown. `paid` = DOKU menyatakan lunas dan sudah diproses;
     * `closed` = pasti belum dibayar; `unknown` = DOKU tidak menjawab jelas (termasuk kartu yang menunggu bank).
     *
     * @return 'paid'|'closed'|'unknown'
     */
    public function expiryState(Order $order): string
    {
        if (! $this->enabled()) {
            return 'unknown';
        }

        try {
            $response = $this->statusResponse($order->order_number);
        } catch (Throwable $e) {
            Log::warning('DOKU status request failed', ['order' => $order->order_number, 'error' => $e->getMessage()]);

            return 'unknown';
        }

        // Pembeli tidak pernah sampai membuat transaksi.
        if ($response->status() === 404 && $response->json('error.code') === 'data_not_found') {
            return 'closed';
        }

        $payload = $response->successful() ? $response->json() : null;

        if (! is_array($payload) || data_get($payload, 'order.invoice_number') !== $order->order_number) {
            return 'unknown';
        }

        return match (data_get($payload, 'transaction.status')) {
            'SUCCESS' => $this->apply($payload) === 'ok' ? 'paid' : 'unknown',
            'PENDING', 'EXPIRED', 'FAILED' => 'closed',
            default => 'unknown',
        };
    }

    /** Jawaban mentah Check Status; juga dipakai tombol "Cek ke API" di Pengaturan. */
    public function statusResponse(string $orderNumber): Response
    {
        return $this->send('get', '/orders/v1/status/'.rawurlencode($orderNumber));
    }

    /** @return array<mixed>|null null = tidak ada transaksi atau DOKU tak terjangkau */
    private function fetchStatus(Order $order): ?array
    {
        try {
            $response = $this->statusResponse($order->order_number);
        } catch (Throwable $e) {
            Log::warning('DOKU status request failed', ['order' => $order->order_number, 'error' => $e->getMessage()]);

            return null;
        }

        $payload = $response->successful() ? $response->json() : null;

        // Jawaban harus menyebut pesanan yang ditanyakan.
        return is_array($payload) && data_get($payload, 'order.invoice_number') === $order->order_number ? $payload : null;
    }

    /**
     * Sama artinya dengan MidtransService::cancelTransaction: `none`, `cancelled`, atau `paid`. Bila DOKU tidak memastikan
     * pembayarannya tertutup, ValidationException `gateway_unreachable` (pesanan tetap berjalan lalu kedaluwarsa sendiri).
     * API pembatalan DOKU hanya untuk VA dan QRIS dan harus dinyalakan di dashboard DOKU (Order Cancellation).
     */
    public function cancelTransaction(Order $order): string
    {
        if (blank($order->payment_url)) {
            return 'none';
        }

        // Pembayaran sudah dibuat tetapi kunci hilang: tidak bisa dipastikan tertutup.
        if (! $this->enabled()) {
            throw ValidationException::withMessages(['order' => 'gateway_unreachable']);
        }

        $transaction = data_get($this->fetchStatus($order), 'transaction.status');

        if ($transaction === 'SUCCESS') {
            return 'paid';
        }

        if ($transaction === 'EXPIRED') {
            return 'cancelled';
        }

        try {
            $response = $this->send('post', self::CANCEL_PATH, [
                'order' => ['invoice_number' => $order->order_number],
                'payment' => ['original_request_id' => $order->payment_request_id],
                'note' => 'Cancelled by customer',
            ]);

            if ($response->successful()) {
                return 'cancelled';
            }

            Log::warning('DOKU cancel not accepted', ['order' => $order->order_number, 'status' => $response->status()]);
        } catch (Throwable $e) {
            Log::warning('DOKU cancel request failed', ['order' => $order->order_number, 'error' => $e->getMessage()]);
        }

        throw ValidationException::withMessages(['order' => 'gateway_unreachable']);
    }

    /** @param  array<string, mixed>|null  $data */
    private function send(string $method, string $path, ?array $data = null, ?string $requestId = null): Response
    {
        $requestId ??= (string) Str::uuid();
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $body = $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR);
        $base = config('services.doku.is_production') ? 'https://api.doku.com' : 'https://api-sandbox.doku.com';

        $request = Http::withHeaders([
            'Client-Id' => (string) config('services.doku.client_id'),
            'Request-Id' => $requestId,
            'Request-Timestamp' => $timestamp,
            'Signature' => $this->signature($requestId, $timestamp, $path, $body),
        ])->acceptJson()->timeout(15)->connectTimeout(5);

        return $method === 'get'
            ? $request->get($base.$path)
            : $request->withBody($body, 'application/json')->post($base.$path);
    }
}
