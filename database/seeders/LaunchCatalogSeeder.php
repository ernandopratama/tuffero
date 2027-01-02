<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\InventoryService;
use App\Services\ProductService;
use RuntimeException;

/**
 * Isi katalog production sebelum pemesanan dibuka (D-305): 21 produk kue Tuffero, langsung tayang, TANPA stok, jadi belum bisa dipesan.
 * Produk kolaborasi (Terasi Oven King, Sambal Bebek) menunggu foto bersih. SKU yang sudah ada dilewati dan tidak diubah, termasuk
 * yang sudah dijadikan draf dari dashboard. Jalankan dengan php artisan db:seed --class=LaunchCatalogSeeder --force.
 */
class LaunchCatalogSeeder extends CatalogDraftSeeder
{
    public function run(ProductService $products, InventoryService $inventory): void
    {
        $actor = User::role('super-admin')->orderBy('id')->first() ?? throw new RuntimeException('Akun super-admin belum ada.');
        $rows = array_values(array_filter($this->rows(), fn (array $row) => ! str_starts_with($row['sku'], 'TERASI-') && ! str_starts_with($row['sku'], 'BUMBU-')));

        foreach ($this->import($products, $rows) as $product) {
            $products->updateProduct($product, ['is_published' => true], $actor);
        }
    }
}
