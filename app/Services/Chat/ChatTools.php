<?php

namespace App\Services\Chat;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\Shipping\ShippingProvider;
use App\Services\VisitorTracker;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Tool baca-saja untuk asisten AI chat toko (D-061, D-164). Model hanya memilih tool dan mengisi argumen;
 * semua pemeriksaan (format, kecocokan kontak, batas percobaan) dijalankan di sini, jadi tidak bisa dilewati lewat prompt.
 * Tidak ada tool yang mengubah pesanan, harga, stok, atau refund (BR-18).
 * Satu objek per permintaan chat: menyimpan nomor pesanan yang terverifikasi untuk ringkasan WhatsApp.
 */
class ChatTools
{
    /** Batas pemanggilan tool per pertanyaan, supaya satu pertanyaan tidak menjadi banyak tebakan. */
    private const MAX_ORDER_LOOKUPS = 2;

    private int $orderLookups = 0;

    private ?string $foundOrder = null;

    public function __construct(private ShippingProvider $shipping, private string $ip) {}

    /**
     * Definisi tool untuk Claude API (kunci camelCase sesuai SDK PHP). Urutan tetap agar prompt cache tidak pecah.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            [
                'name' => 'check_order_status',
                'description' => 'Look up the status of one Tuffero order. Call it only when the customer has given both the order number (format TF2611-123456) and the email address or phone number used for that order in this conversation. Never guess or invent either value; if one is missing, ask the customer for it instead. Returns the status, courier, service, tracking number, and payment deadline, or found=false when the pair does not match.',
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_number' => ['type' => 'string', 'description' => 'Order number exactly as the customer wrote it; Tuffero order numbers look like TF2611-123456'],
                        'contact' => ['type' => 'string', 'description' => 'Email address or phone number exactly as the customer wrote it'],
                    ],
                    'required' => ['order_number', 'contact'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'shipping_rates',
                'description' => 'Estimate shipping cost from the Tuffero warehouse in Malang for one catalog product. Call it only when the customer has given the product, the quantity, and a 5-digit Indonesian postal code. Use the SKU from the catalog. Returns courier options with fees in Rupiah, or available=false.',
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'sku' => ['type' => 'string', 'description' => 'SKU from the catalog'],
                        'quantity' => ['type' => 'integer', 'description' => 'Number of items, at least 1'],
                        'postal_code' => ['type' => 'string', 'description' => '5-digit destination postal code'],
                    ],
                    'required' => ['sku', 'quantity', 'postal_code'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * Jalankan satu tool. Hasil selalu array kecil tanpa nama, alamat, email, atau HP pelanggan.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function run(string $name, array $input): array
    {
        return match ($name) {
            'check_order_status' => $this->orderStatus($input),
            'shipping_rates' => $this->shippingRates($input),
            default => ['error' => 'unknown_tool'],
        };
    }

    public function foundOrder(): ?string
    {
        return $this->foundOrder;
    }

    /** @param array<string, mixed> $input */
    private function orderStatus(array $input): array
    {
        $number = is_string($input['order_number'] ?? null) ? Str::upper(trim($input['order_number'])) : '';
        $contact = is_string($input['contact'] ?? null) ? trim($input['contact']) : '';
        if ($number === '' || $contact === '' || mb_strlen($number) > 20 || mb_strlen($contact) > 190) {
            return ['found' => false, 'error' => 'missing_or_invalid_input'];
        }

        // Seperti batas Cek Pesanan (order-lookup): per pasangan nomor dan IP, per nomor, dan per IP. Di sini yang berhasil ikut dihitung.
        $keys = [
            ["chat-ai-order-pair|{$number}|{$this->ip}", 5, 900],
            ["chat-ai-order-number|{$number}", 20, 900],
            ["chat-ai-order-ip|{$this->ip}", 10, 60],
        ];
        if (++$this->orderLookups > self::MAX_ORDER_LOOKUPS || collect($keys)->contains(fn (array $k) => RateLimiter::tooManyAttempts($k[0], $k[1]))) {
            VisitorTracker::limitHit('chat-order', $this->ip);

            return ['found' => false, 'error' => 'too_many_attempts'];
        }
        foreach ($keys as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }

        $order = Order::findForContact($number, $contact)?->load('shipment');
        if (! $order) {
            return ['found' => false];
        }

        $this->foundOrder = $order->order_number;

        return [
            'found' => true,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'courier' => $order->shipping_courier,
            'service' => $order->shipping_service,
            'tracking_number' => $order->shipment?->waybill_id,
            'payment_deadline' => $order->status === Order::PENDING_PAYMENT ? $order->expires_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i').' WIB' : null,
        ];
    }

    /** @param array<string, mixed> $input */
    private function shippingRates(array $input): array
    {
        $sku = is_string($input['sku'] ?? null) ? trim($input['sku']) : '';
        $quantity = is_int($input['quantity'] ?? null) ? $input['quantity'] : 0;
        $postal = is_string($input['postal_code'] ?? null) ? trim($input['postal_code']) : '';
        if ($sku === '' || mb_strlen($sku) > 64 || $quantity < 1 || $quantity > 999 || ! preg_match('/^\d{5}$/', $postal)) {
            return ['available' => false, 'error' => 'missing_or_invalid_input'];
        }

        // Tiap cek memotong saldo penyedia ongkir: batas sama dengan chat-rates (5 per jam per IP, D-076).
        $key = "chat-ai-rates|{$this->ip}";
        if (RateLimiter::tooManyAttempts($key, 5)) {
            VisitorTracker::limitHit('chat-rates', $this->ip);

            return ['available' => false, 'error' => 'too_many_attempts'];
        }

        $variant = ProductVariant::where('sku', $sku)
            ->where('is_active', true)
            ->whereHas('product', fn ($query) => $query->where('is_published', true))
            ->first();
        if (! $variant) {
            return ['available' => false, 'error' => 'unknown_product'];
        }

        RateLimiter::hit($key, 3600);
        // Berat dihitung server dari data varian, sama seperti form Cek Ongkir.
        try {
            $rates = $this->shipping->rates(['postal_code' => $postal], $variant->weight_gram * min($quantity, $variant->max_order_quantity));
        } catch (\Throwable) {
            // Penyedia ongkir gagal atau kode pos ditolak: model menyarankan checkout atau WhatsApp.
            return ['available' => false];
        }

        return $rates === []
            ? ['available' => false]
            : ['available' => true, 'rates' => array_map(fn (array $rate) => ['label' => $rate['label'], 'fee' => $rate['fee']], $rates)];
    }
}
