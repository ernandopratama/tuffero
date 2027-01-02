<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductImage;
use App\Models\ProductReview;
use App\Models\ProductType;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\StoreReview;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Katalog publik toko: hanya produk tayang dan varian aktif. Stok dan data internal tidak dikirim.
 * Dipakai API /api/v1/catalog dan halaman Blade, supaya aturan tayang hanya ada di satu tempat.
 */
class StoreCatalogService
{
    public function __construct(private DiscountService $discounts) {}

    /** @var Collection<int, array<string, mixed>>|null */
    private ?Collection $items = null;

    private ?bool $pricesHidden = null;

    public function pricesHidden(): bool
    {
        return $this->pricesHidden ??= SiteLock::ordersLocked(request());
    }

    /**
     * @return EloquentCollection<int, Product>
     */
    public function publishedProducts(): EloquentCollection
    {
        // shortcut: semua produk dikirim sekaligus karena toko menyaring di browser; beri halaman bila produk tayang melewati beberapa ratus.
        return Product::query()->forSale()
            ->whereHas('variants', fn ($query) => $query->where('is_active', true))
            ->with(['variants' => fn ($query) => $query->where('is_active', true)->orderBy('id'), 'images', 'category', 'type'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Satu baris toko = satu SKU.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function items(): Collection
    {
        // Seluruh perhitungan di dalam ??=: sebelumnya query produk, stok, dan harga berjalan lagi di setiap panggilan walau hasilnya sudah tersimpan.
        return $this->items ??= (function () {
            $products = $this->publishedProducts();
            $available = InventoryStock::availableByVariant($products->flatMap->variants->pluck('id'));
            $prices = $this->discounts->prices($products->flatMap->variants, $this->discounts->memberId());
            $ratings = $this->ratings($products->modelKeys());

            return $products
                ->flatMap(fn (Product $product) => $product->variants->map(fn (ProductVariant $variant) => $this->storeItem($product, $variant, ($available[$variant->id] ?? 0) > 0, $prices[$variant->id], $ratings[$product->id] ?? null)))
                ->values();
        })();
    }

    /**
     * Produk dalam kampanye (item toko), dengan harga yang berlaku bagi pelanggan ini. Untuk kampanye flash sale
     * ditambah jumlah terjual selama periode kampanye (pesanan yang belum batal atau kedaluwarsa).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function campaignItems(Campaign $campaign): Collection
    {
        $variantIds = $campaign->discounts()->where('is_active', true)->pluck('product_variant_id');
        $skus = ProductVariant::whereIn('id', $variantIds)->pluck('sku', 'id');

        $sold = $campaign->is_flash && $variantIds->isNotEmpty()
            ? OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereIn('order_items.product_variant_id', $variantIds)
                ->whereIn('orders.status', [Order::AWAITING_APPROVAL, Order::PENDING_PAYMENT, Order::PAID, Order::PROCESSING, Order::SHIPPED, Order::COMPLETED])
                ->whereBetween('orders.created_at', [$campaign->starts_at, $campaign->ends_at])
                ->groupBy('order_items.product_variant_id')
                ->selectRaw('order_items.product_variant_id as variant_id, sum(order_items.quantity) as sold')
                ->pluck('sold', 'variant_id')
            : collect();

        $soldBySku = $skus->mapWithKeys(fn (string $sku, int $id) => [strtolower($sku) => (int) ($sold[$id] ?? 0)]);

        $rows = [];
        foreach ($this->items() as $item) {
            $key = strtolower($item['sku']);
            if ($soldBySku->has($key)) {
                $rows[] = $this->withSold($item, $campaign->is_flash ? $soldBySku[$key] : null);
            }
        }

        return collect($rows);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function withSold(array $item, ?int $sold): array
    {
        $item['sold'] = $sold;

        return $item;
    }

    /**
     * SKU (huruf kecil) yang paling banyak terjual dari pesanan yang sudah dibayar dalam $days hari terakhir, terbanyak dulu.
     * Dipakai bagian produk di beranda; jumlah terjual tidak ditampilkan ke pelanggan.
     *
     * @return list<string>
     */
    public function bestSellerSkus(int $days, int $limit): array
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
            ->where('orders.payment_status', 'paid')
            ->where('orders.paid_at', '>=', now()->subDays($days))
            ->groupBy('product_variants.sku')
            ->selectRaw('product_variants.sku as sku, sum(order_items.quantity) as sold')
            ->orderByDesc('sold')->orderBy('product_variants.sku')
            ->limit($limit)
            ->pluck('sku')
            ->map(fn (string $sku) => strtolower($sku))
            ->all();
    }

    /**
     * Kategori aktif yang punya produk tayang, beserta jenis yang punya produk tayang, untuk filter katalog.
     * Kategori dan jenis dikelola dari dashboard (Super Admin dan Admin Toko).
     *
     * @return Collection<int, array{slug: string, name: array{id: string, en: string}, types: array<int, array{slug: string, name: array{id: string, en: string}}>}>
     */
    public function categories(): Collection
    {
        $items = $this->items();
        $usedCategories = $items->pluck('cat')->filter()->unique();
        $usedTypes = $items->pluck('type')->filter()->unique();

        return ProductCategory::where('is_active', true)
            ->with(['types' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->filter(fn (ProductCategory $category) => $usedCategories->contains($category->slug))
            ->map(fn (ProductCategory $category) => [
                'slug' => $category->slug,
                'name' => ['id' => $category->name_id, 'en' => $category->name_en],
                'types' => $category->types->filter(fn (ProductType $type) => $usedTypes->contains($type->slug))->map(fn (ProductType $type) => [
                    'slug' => $type->slug,
                    'name' => ['id' => $type->name_id, 'en' => $type->name_en],
                ])->values()->all(),
            ])
            ->values();
    }

    /**
     * Ulasan toko yang tayang, dikelola Admin Toko (D-055). Bila belum ada, dipakai data Google Maps yang diambil 2026-11-03.
     *
     * @return array{rating: float, count: int, reviews: array<int, array<string, mixed>>}
     */
    public function reviews(): array
    {
        $settings = Setting::whereIn('key', ['reviews.rating', 'reviews.count'])->pluck('value', 'key');
        $reviews = StoreReview::where('is_published', true)->orderByDesc('id')->limit(20)->get(['author_name', 'body']);

        return [
            'rating' => (float) ($settings['reviews.rating'] ?? 0) ?: (float) config('store_catalog.google_rating'),
            'count' => (int) ($settings['reviews.count'] ?? 0) ?: (int) config('store_catalog.google_review_count'),
            'reviews' => $reviews->isNotEmpty()
                ? $reviews->toArray()
                : array_map(fn (array $r) => ['author_name' => $r['name'], 'body' => $r['text']], config('store_catalog.google_reviews')),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $sku): ?array
    {
        return $this->items()->first(fn (array $item) => strtolower($item['sku']) === strtolower($sku));
    }

    /**
     * Isi kartu produk di chat (AI dan CS); null bila produknya tidak tayang. Harga mengikuti pelanggan yang sedang membuka.
     *
     * @return array{sku: string, name: string, price: int|null, normal: int|null, in_stock: bool, path: string, photo: string|null}|null
     */
    public function card(string $sku, string $lang): ?array
    {
        $item = $this->find($sku);

        return $item ? [
            'sku' => $item['sku'],
            'name' => $item['name'][$lang] ?? $item['name']['id'],
            'price' => $item['price'],
            'normal' => $item['normal'],
            'in_stock' => $item['in_stock'],
            'path' => $item['path'],
            'photo' => $item['photos'][0]['src'] ?? null,
        ] : null;
    }

    /**
     * Rata-rata bintang per produk (semua varian), hanya dari ulasan pembeli yang tampil. Produk tanpa ulasan tidak punya baris.
     *
     * @param  list<int>  $productIds
     * @return array<int, array{avg: float, count: int}>
     */
    public function ratings(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return ProductReview::where('is_published', true)->whereIn('product_id', $productIds)
            ->groupBy('product_id')
            ->selectRaw('product_id, avg(rating) as avg_rating, count(*) as total')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->product_id => ['avg' => round((float) $row->avg_rating, 1), 'count' => (int) $row->total]])
            ->all();
    }

    /** @param  array{avg: float, count: int}|null  $rating */
    private function storeItem(Product $product, ProductVariant $variant, bool $inStock, int $price, ?array $rating = null): array
    {
        $category = $product->category?->is_active ? $product->category : null;
        $type = $category && $product->type?->is_active ? $product->type : null;
        // Nama Inggris dari database (D-065); kosong berarti jatuh kembali ke nama Indonesia.
        $multi = $product->variants->count() > 1;
        $name = $multi ? "{$product->name} {$variant->name}" : $product->name;
        $nameEn = $product->name_en ?: $product->name;
        if ($multi) {
            $nameEn .= ' '.($variant->name_en ?: $variant->name);
        }

        return [
            'sku' => $variant->sku,
            'path' => '/produk/'.strtolower($variant->sku),
            'cat' => $category?->slug,
            'type' => $type?->slug,
            'cat_name' => $category ? ['id' => $category->name_id, 'en' => $category->name_en] : null,
            'type_name' => $type ? ['id' => $type->name_id, 'en' => $type->name_en] : null,
            'name' => ['id' => $name, 'en' => $nameEn],
            'description' => $product->description,
            'description_en' => $product->description_en,
            'badges' => $product->badges ?? [],
            'team_only' => $product->team_only,
            'in_stock' => $inStock,
            // Rata-rata bintang ulasan pembeli yang tampil; null bila belum ada ulasan (kartu tidak menampilkan bintang).
            'rating' => $rating,
            'max_quantity' => $variant->max_order_quantity,
            // price = harga bayar (setelah diskon produk untuk pelanggan ini); normal = harga coret.
            // D-305: null selama kunci pemesanan menyala; angkanya sengaja tidak pernah sampai ke browser pengunjung biasa.
            'price' => $this->pricesHidden() ? null : $price,
            'normal' => $this->pricesHidden() ? null : ($variant->compare_at_price ?: $variant->price),
            'pack' => $variant->weight_gram,
            'net' => $variant->net_weight_gram,
            'shelf' => $this->shelf($variant->shelf_life_days),
            'photos' => $product->images->map(fn (ProductImage $image) => [
                'src' => $this->encodePath('/storage/'.$image->path),
                'alt' => $image->alt,
            ])->values()->all(),
        ];
    }

    // 30 hari tampil sebagai 1 bulan, 365 hari sebagai 1 tahun, sesuai satuan data produk.
    /**
     * @return array{int, string}|null
     */
    private function shelf(?int $days): ?array
    {
        if (! $days) {
            return null;
        }
        if ($days % 365 === 0) {
            return [$days / 365, 'year'];
        }
        if ($days % 30 === 0) {
            return [$days / 30, 'month'];
        }

        return [$days, 'day'];
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
