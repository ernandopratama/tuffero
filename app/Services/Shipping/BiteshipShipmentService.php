<?php

namespace App\Services\Shipping;

use App\Models\Order;
use App\Models\Refund;
use App\Models\RefundReturn;
use App\Models\Shipment;
use App\Models\Warehouse;
use App\Models\WebhookRejection;
use App\Services\OrderStatusService;
use App\Services\RefundReturnService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Order pengiriman di Biteship (D-082): dibuat saat admin menekan Kirim, kurir menjemput di gudang. Kunci API hanya di server (BR-20).
 * Webhook order.status memperbarui status paket; keaslian dibuktikan rahasia bersama (Biteship tidak mendokumentasikan tanda tangan).
 */
class BiteshipShipmentService
{
    private const COURIERS = ['jnt', 'sicepat'];

    public function enabled(): bool
    {
        return filled(config('services.biteship.key')) && filled(Warehouse::originPostalCode());
    }

    public function supports(Order $order): bool
    {
        return $this->enabled() && in_array($order->shipping_courier, self::COURIERS, true);
    }

    /**
     * Membuat order di Biteship. Dipanggil di dalam transaksi + kunci baris pesanan oleh OrderStatusService::shipViaBiteship,
     * jadi satu pesanan tidak bisa membuat dua order. reference_id = nomor pesanan (unik di Biteship) sebagai pengaman kedua.
     *
     * @return array{provider_order_id: string, tracking_id: ?string, waybill_id: ?string, routing_code: ?string, status: string}
     */
    public function createOrder(Order $order): array
    {
        $warehouse = Warehouse::findOrFail($order->warehouse_id);
        $address = $order->shipping_address;

        if (blank($warehouse->address) || blank($warehouse->postal_code) || blank($warehouse->phone)) {
            throw ValidationException::withMessages(['status' => 'Alamat, kode pos, atau telepon gudang belum diisi. Lengkapi di menu Operasional > Gudang (jika tidak punya akses ubah, minta Super Admin atau Admin Toko), atau pilih Resi manual.']);
        }

        // Titik rumah dari peta checkout (opsional): koordinat tujuan + tautan Google Maps di catatan supaya kurir bisa langsung navigasi.
        $pin = isset($address['latitude'], $address['longitude']) ? ['latitude' => (float) $address['latitude'], 'longitude' => (float) $address['longitude']] : null;
        $origin = $warehouse->latitude !== null && $warehouse->longitude !== null ? ['latitude' => (float) $warehouse->latitude, 'longitude' => (float) $warehouse->longitude] : null;

        return $this->submitOrder([
            'origin_coordinate' => $origin,
            'destination_coordinate' => $pin,
            'destination_note' => $pin ? "Titik rumah: https://maps.google.com/?q={$pin['latitude']},{$pin['longitude']}" : null,
            // Nama toko, bukan nama gudang internal: kurir menampilkannya ke staf di chat penjemputan (17 Des 2026).
            'origin_contact_name' => 'Tuffero Bakery',
            'origin_contact_phone' => $warehouse->phone,
            'origin_address' => $warehouse->address,
            'origin_postal_code' => (int) $warehouse->postal_code,
            'origin_collection_method' => 'pickup',
            'destination_contact_name' => (string) ($address['recipient'] ?? $order->customer_name),
            'destination_contact_phone' => $this->localPhone((string) ($address['phone'] ?? $order->customer_phone)),
            ...($order->customer_email !== '' ? ['destination_contact_email' => $order->customer_email] : []),
            'destination_address' => Order::addressLine($address),
            'destination_postal_code' => (int) ($address['postal_code'] ?? 0),
            'courier_company' => $order->shipping_courier,
            'courier_type' => $order->shipping_service,
            'delivery_type' => 'now',
            'reference_id' => $order->order_number,
            'items' => $order->items->map(fn ($item) => [
                'name' => mb_substr(trim($item->product_name_snapshot.' '.$item->variant_name_snapshot), 0, 100),
                'value' => $item->unit_price,
                'quantity' => $item->quantity,
                'weight' => max(1, (int) $item->weight_gram_snapshot),
            ])->values()->all(),
        ], 'isi nomor resi manual');
    }

    /**
     * Order kurir untuk barang retur (D-239): asal = alamat pelanggan, tujuan = gudang pesanan. Dipanggil RefundReturnService::issue di
     * dalam transaksi + kunci baris refund. reference_id = nomor refund, ditambah urutan bila resi sebelumnya batal atau kedaluwarsa.
     *
     * @return array{provider_order_id: string, tracking_id: ?string, waybill_id: ?string, routing_code: ?string, status: string}
     */
    public function createReturnOrder(RefundReturn $return, Refund $refund): array
    {
        $order = $refund->order;
        $warehouse = Warehouse::findOrFail($order->warehouse_id);
        $address = $return->pickup_address;

        // Pesan menyebut penyebab yang sebenarnya, supaya staf tidak mencari di menu Gudang saat yang kosong kunci server.
        if (blank(config('services.biteship.key'))) {
            throw ValidationException::withMessages(['status' => 'Biteship belum tersambung: kunci API Biteship di server belum diisi. Hubungi Super Admin atau pengelola server.']);
        }
        $missing = array_keys(array_filter(['alamat' => $warehouse->address, 'kode pos' => $warehouse->postal_code, 'telepon' => $warehouse->phone], 'blank'));
        if ($missing !== []) {
            throw ValidationException::withMessages(['status' => "Data {$warehouse->name} belum lengkap: ".implode(', ', $missing).' belum diisi (menu Operasional > Gudang).']);
        }

        return $this->submitOrder([
            'origin_coordinate' => isset($address['latitude'], $address['longitude']) ? ['latitude' => (float) $address['latitude'], 'longitude' => (float) $address['longitude']] : null,
            'destination_coordinate' => $warehouse->latitude !== null && $warehouse->longitude !== null ? ['latitude' => (float) $warehouse->latitude, 'longitude' => (float) $warehouse->longitude] : null,
            'origin_contact_name' => (string) ($address['recipient'] ?? $order->customer_name),
            'origin_contact_phone' => $this->localPhone((string) ($address['phone'] ?? $order->customer_phone)),
            'origin_address' => Order::addressLine($address),
            'origin_postal_code' => (int) ($address['postal_code'] ?? 0),
            'origin_collection_method' => $return->collection_method,
            'destination_contact_name' => 'Tuffero Bakery',
            'destination_contact_phone' => $warehouse->phone,
            'destination_address' => $warehouse->address,
            'destination_postal_code' => (int) $warehouse->postal_code,
            'courier_company' => $return->courier_code,
            'courier_type' => $return->service_code,
            'delivery_type' => 'now',
            'reference_id' => $refund->refund_number.($return->attempt > 1 ? '-'.$return->attempt : ''),
            'items' => $refund->items->map(fn ($line) => [
                'name' => mb_substr(trim('Retur '.$line->orderItem->product_name_snapshot.' '.$line->orderItem->variant_name_snapshot), 0, 100),
                'value' => $line->unit_price_snapshot,
                'quantity' => $line->quantity,
                'weight' => max(1, (int) $line->orderItem->weight_gram_snapshot),
            ])->values()->all(),
        ], 'periksa dashboard Biteship');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  string  $fallback  saran untuk staf bila gagal
     * @return array{provider_order_id: string, tracking_id: ?string, waybill_id: ?string, routing_code: ?string, status: string}
     */
    private function submitOrder(array $payload, string $fallback): array
    {
        $reference = $payload['reference_id'];

        try {
            $response = Http::baseUrl((string) config('services.biteship.base_url'))
                ->withHeaders(['Authorization' => (string) config('services.biteship.key')])
                ->acceptJson()
                ->timeout(20)
                ->connectTimeout(5)
                ->post('/v1/orders', array_filter($payload, fn ($value) => $value !== null));
        } catch (Throwable $e) {
            Log::warning('Biteship order request failed.', ['order' => $reference, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages(['status' => "Biteship tidak dapat dihubungi. Coba lagi sebentar, atau {$fallback}."]);
        }

        if (! $response->successful() || ! $response->json('success') || blank($response->json('id'))) {
            Log::warning('Biteship order rejected.', ['order' => $reference, 'status' => $response->status(), 'code' => $response->json('code'), 'error' => $response->json('error')]);

            throw ValidationException::withMessages(['status' => match ((int) $response->json('code')) {
                40002060 => "Order ini sudah pernah dibuat di Biteship. Periksa dashboard Biteship, atau {$fallback}.",
                default => 'Biteship menolak pengiriman: '.mb_substr((string) $response->json('error', 'alasan tidak diketahui'), 0, 200).". Perbaiki, atau {$fallback}.",
            }]);
        }

        return [
            'provider_order_id' => (string) $response->json('id'),
            'tracking_id' => $response->json('courier.tracking_id'),
            'waybill_id' => $response->json('courier.waybill_id'),
            // Kode sortir kurir; sering null. Data dari luar, jadi hanya bentuk kode (huruf, angka, spasi, tanda hubung) yang disimpan.
            'routing_code' => is_string($code = $response->json('courier.routing_code')) && preg_match('/^[A-Za-z0-9 -]{1,64}$/', trim($code)) ? trim($code) : null,
            'status' => (string) $response->json('status', 'confirmed'),
        ];
    }

    /**
     * Membatalkan order kurir di Biteship (POST /v1/orders/{id}/cancel). Idempoten: order yang sudah dibatalkan dianggap berhasil.
     * Dipanggil di dalam transaksi + kunci baris pesanan. Gagal (Biteship menolak karena kurir sudah mengambil, atau tak terjangkau)
     * = ValidationException tanpa mengubah apa pun. Status kurir mana yang masih bisa dibatalkan tidak didokumentasikan Biteship;
     * penolakannya (galat 40002053) diteruskan apa adanya.
     */
    public function cancelOrder(Shipment $shipment, string $reason): void
    {
        if ($shipment->provider !== 'biteship' || $shipment->status === 'cancelled') {
            return;
        }

        $this->cancelById((string) $shipment->provider_order_id, $reason);
        $shipment->update(['status' => 'cancelled']);
        Cache::forget("biteship:tracking:{$shipment->courier_code}:{$shipment->waybill_id}");
    }

    /** Membatalkan order kurir retur (D-239); pemanggil yang mengubah barisnya. Aturan gagal sama dengan cancelOrder. */
    public function cancelReturnOrder(RefundReturn $return, string $reason): void
    {
        $this->cancelById((string) $return->provider_order_id, $reason);
    }

    private function cancelById(string $providerOrderId, string $reason): void
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages(['status' => 'Kunci Biteship belum diisi, jadi order kurir tidak bisa dibatalkan otomatis. Batalkan di dashboard Biteship, lalu hubungi Super Admin.']);
        }

        try {
            $response = Http::baseUrl((string) config('services.biteship.base_url'))
                ->withHeaders(['Authorization' => (string) config('services.biteship.key')])
                ->acceptJson()
                ->timeout(20)
                ->connectTimeout(5)
                ->post('/v1/orders/'.rawurlencode($providerOrderId).'/cancel', [
                    'cancellation_reason_code' => 'others',
                    'cancellation_reason' => mb_substr($reason, 0, 100),
                ]);
        } catch (Throwable $e) {
            Log::warning('Biteship cancel request failed.', ['order' => $providerOrderId, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages(['status' => 'Biteship tidak dapat dihubungi. Coba lagi sebentar.']);
        }

        $error = (string) $response->json('error', '');
        // 40002053: "Cannot cancel order because order already {status}". Bila status itu sudah "cancelled", tujuan tercapai.
        $alreadyCancelled = (int) $response->json('code') === 40002053 && str_contains(strtolower($error), 'cancelled');

        if (! ($response->successful() && $response->json('success')) && ! $alreadyCancelled) {
            Log::warning('Biteship cancel rejected.', ['order' => $providerOrderId, 'status' => $response->status(), 'code' => $response->json('code'), 'error' => $error]);

            throw ValidationException::withMessages(['status' => 'Biteship tidak bisa membatalkan order kurir ('.mb_substr($error !== '' ? $error : 'alasan tidak diketahui', 0, 160).'). Pesanan yang sudah diambil kurir tidak bisa dibatalkan.']);
        }
    }

    /**
     * Webhook Biteship. Mengembalikan false hanya untuk rahasia salah (403). Event tak dikenal atau paket tak ada: true (200) supaya Biteship tidak mengulang.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhook(array $payload, ?string $secret, OrderStatusService $orders): bool
    {
        // Biteship menguji URL saat webhook dibuat dengan body kosong dan wajib dijawab 200. Tanpa event tidak ada data yang diproses.
        if (! isset($payload['event'])) {
            return true;
        }

        $expected = (string) config('services.biteship.webhook_secret');

        if ($expected === '' || ! is_string($secret) || ! hash_equals($expected, $secret)) {
            Log::warning('Biteship webhook rejected.');
            WebhookRejection::record('biteship', 'invalid_secret');

            return false;
        }

        $event = $payload['event'];
        $biteshipId = $payload['order_id'] ?? null;

        if (! in_array($event, ['order.status', 'order.waybill_id'], true) || ! is_string($biteshipId) || $biteshipId === '') {
            return true;
        }

        // Dokumentasi menulis status camelCase (inTransit); disimpan snake_case supaya konsisten.
        $status = is_string($payload['status'] ?? null) ? mb_substr(Str::snake($payload['status']), 0, 30) : null;
        $waybill = $payload['courier_waybill_id'] ?? null;
        $waybill = is_string($waybill) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $waybill) ? $waybill : null;

        $shipment = Shipment::where('provider', 'biteship')->where('provider_order_id', $biteshipId)->first();

        if (! $shipment) {
            // Bukan pengiriman pesanan: mungkin barang retur (D-239).
            if ($return = RefundReturn::where('provider_order_id', $biteshipId)->first()) {
                app(RefundReturnService::class)->applyCarrierUpdate($return, $status, $waybill);
                Cache::forget("biteship:tracking:{$return->courier_code}:{$return->waybill_id}");
            }

            return true;
        }

        $shipment->setDriver($payload['courier_driver_name'] ?? null, $payload['courier_driver_phone'] ?? null);
        $orders->applyCarrierUpdate($shipment, $status, $waybill);

        // Riwayat berikutnya harus segar dari Biteship, bukan dari cache 15 menit.
        Cache::forget("biteship:tracking:{$shipment->courier_code}:{$shipment->waybill_id}");

        return true;
    }

    private function localPhone(string $phone): string
    {
        return preg_replace('/^\+62/', '0', $phone);
    }
}
