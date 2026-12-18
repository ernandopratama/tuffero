<?php

namespace Database\Seeders;

use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\Concerns\SampleData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Dua pesanan Selesai contoh milik satu akun pelanggan, siap dinilai (belum ada ulasan): untuk mencoba form ulasan, foto galeri,
 * dan foto kamera di lokal. Pesanan 1 berisi dua barang, pesanan 2 satu barang, dari varian aktif produk tayang.
 * Akun: REVIEW_SAMPLE_EMAIL bila diisi, selain itu pelanggan1@tuffero.test. Aman diulang: pesanan dikenali dari nomornya dan
 * tidak dibuat dua kali (ulasan yang sudah dikirim tetap ada). Ditolak di production.
 * Jalankan dengan php artisan db:seed --class=ReviewableOrderSampleSeeder.
 */
class ReviewableOrderSampleSeeder extends Seeder
{
    use SampleData;

    public function run(): void
    {
        if ($this->refuseInProduction()) {
            return;
        }

        $email = env('REVIEW_SAMPLE_EMAIL', 'pelanggan1@tuffero.test');
        $user = User::where('email', $email)->first();
        $warehouseId = Warehouse::where('code', 'MLG')->value('id');
        $variants = ProductVariant::where('is_active', true)
            ->whereHas('product', fn ($q) => $q->where('is_published', true))
            ->with('product')->orderBy('id')->get()->unique('product_id')->take(3)->values();

        if (! $user || ! $warehouseId || $variants->count() < 3) {
            $this->command?->warn('Dilewati: butuh akun '.$email.', gudang MLG, dan minimal 3 produk tayang dengan varian aktif.');

            return;
        }

        $made = 0;
        foreach ([1 => [$variants[0], $variants[1]], 2 => [$variants[2]]] as $n => $lines) {
            $number = "TF-CONTOH-NILAI-{$n}";
            if (Order::where('order_number', $number)->exists()) {
                continue;
            }

            $subtotal = collect($lines)->sum(fn ($v) => (int) $v->price);
            $order = Order::create([
                'user_id' => $user->id, 'public_ref' => (string) Str::uuid(), 'order_number' => $number,
                'access_token_hash' => hash('sha256', Str::random(40)), 'idempotency_key' => "contoh-nilai-{$n}", 'warehouse_id' => $warehouseId,
                'customer_name' => $user->name, 'customer_email' => $user->email, 'customer_phone' => '+6281234567890',
                'shipping_address' => ['street' => 'Jl. Contoh Ulasan '.$n, 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
                'shipping_courier' => 'sicepat', 'shipping_service' => 'reg', 'status' => Order::COMPLETED, 'payment_status' => 'paid',
                'shipping_status' => 'delivered', 'subtotal' => $subtotal, 'discount_total' => 0, 'shipping_fee' => 10000, 'total' => $subtotal + 10000,
            ]);

            foreach ($lines as $variant) {
                $order->items()->create([
                    'product_variant_id' => $variant->id, 'sku_snapshot' => $variant->sku, 'product_name_snapshot' => $variant->product->name,
                    'variant_name_snapshot' => $variant->name, 'unit_price' => $variant->price, 'quantity' => 1,
                    'weight_gram_snapshot' => $variant->weight_gram, 'line_total' => $variant->price,
                ]);
            }

            $history = $order->histories()->create(['status_type' => 'order', 'from_status' => Order::SHIPPED, 'to_status' => Order::COMPLETED, 'source' => 'admin']);
            OrderStatusHistory::whereKey($history->id)->update(['created_at' => now()->subDay()]);
            $made++;
        }

        $this->command?->info("{$made} pesanan Selesai contoh dibuat untuk {$email}; buka Akun > Pesanan Saya untuk menilai.");
    }
}
