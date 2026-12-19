<?php

namespace App\Services;

use App\Http\Requests\Admin\ProductRequest;
use App\Http\Requests\Admin\VariantRequest;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\XlsxReader;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Unique;

/**
 * Impor produk dari Excel "Isian Produk Toko Tuffero" (D-242). Satu baris = satu varian; baris bernama produk sama menjadi satu produk.
 * Hanya menambah: SKU atau nama produk yang sudah ada dilewati dan tidak pernah diubah, jadi aturan persetujuan harga (D-186) tidak
 * terlewati. Semua produk masuk sebagai draf, dan satu baris salah membatalkan seluruh impor.
 */
class ProductImportService
{
    public const SHEET = 'Produk';

    public const MAX_ROWS = 300;

    private const WAREHOUSE = 'MLG';

    private const STOCK_NOTE = 'Stok awal (impor Excel)';

    /** Urutan dan judul kolom A sampai R. Kolom sesudahnya (Cek, Catatan pemeriksaan) tidak dibaca. */
    private const COLUMNS = [
        'product' => 'Nama produk', 'category' => 'Kategori', 'type' => 'Jenis', 'description' => 'Deskripsi', 'badges' => 'Lencana',
        'name' => 'Nama varian', 'sku' => 'SKU', 'price' => 'Harga jual (Rp)', 'compare_at_price' => 'Harga normal (Rp)',
        'weight_gram' => 'Berat paket (g)', 'length_cm' => 'Panjang (cm)', 'width_cm' => 'Lebar (cm)', 'height_cm' => 'Tinggi (cm)',
        'net_weight_gram' => 'Berat bersih (g)', 'shelf_life_days' => 'Umur simpan (hari)', 'max_order_quantity' => 'Batas beli per pesanan',
        'low_stock_threshold' => 'Batas stok menipis', 'stock' => 'Stok awal Malang',
    ];

    private const TEXT = ['product', 'category', 'type', 'description', 'badges', 'name', 'sku'];

    private const VARIANT = [
        'sku', 'name', 'price', 'compare_at_price', 'weight_gram', 'length_cm', 'width_cm', 'height_cm', 'net_weight_gram',
        'shelf_life_days', 'max_order_quantity', 'low_stock_threshold',
    ];

    public function __construct(private ProductService $products, private InventoryService $inventory, private ApprovalService $approvals) {}

    /**
     * Memeriksa berkas tanpa menyimpan apa pun.
     *
     * @return array{errors: list<array{row: int, column: string, message: string}>, skipped: list<array{row: int, sku: string, reason: string}>, products: list<array<string, mixed>>}
     */
    public function plan(string $path, User $actor): array
    {
        $rows = $this->rows($path);
        $known = ProductVariant::withTrashed()->with(['product' => fn ($query) => $query->withTrashed()])
            ->whereIn('sku', array_filter(array_column($rows, 'sku')))->get()->keyBy(fn (ProductVariant $variant) => mb_strtoupper($variant->sku));
        $names = Product::whereIn('name', array_filter(array_column($rows, 'product')))->pluck('name')->mapWithKeys(fn (string $name) => [mb_strtolower($name) => true]);
        $categories = ProductCategory::with(['types' => fn ($query) => $query->where('is_active', true)])->where('is_active', true)->get()
            ->keyBy(fn (ProductCategory $category) => mb_strtolower($category->name_id));
        $canStock = $actor->can('stock.adjust');
        $hasWarehouse = Warehouse::where('code', self::WAREHOUSE)->where('is_active', true)->exists();

        $errors = $skipped = $products = $seen = [];
        foreach ($rows as $number => $row) {
            $sku = mb_strtoupper((string) $row['sku']);
            $key = mb_strtolower((string) $row['product']);

            if ($sku !== '' && $variant = $known->get($sku)) {
                $gone = $variant->trashed() || ! $variant->product || $variant->product->trashed();
                $skipped[] = ['row' => $number, 'sku' => $row['sku'], 'reason' => $gone ? 'SKU pernah dipakai produk yang sudah dihapus. Pakai SKU lain.' : 'SKU sudah ada di toko.'];

                continue;
            }
            if ($names->has($key)) {
                $skipped[] = ['row' => $number, 'sku' => (string) $row['sku'], 'reason' => 'Produk dengan nama ini sudah ada di toko. Tambah variannya lewat halaman produk.'];

                continue;
            }

            $problems = $this->validateRow($row);
            if ($sku !== '' && isset($seen[$sku])) {
                $problems[] = ['sku', "SKU sama dengan baris {$seen[$sku]}."];
            }
            $seen[$sku] ??= $number;

            $category = $categories->get(mb_strtolower((string) $row['category']));
            $type = $row['type'] === null ? null : $category?->types->first(fn ($type) => mb_strtolower($type->name_id) === mb_strtolower($row['type']));
            if ($row['category'] !== null && ! $category) {
                $problems[] = ['category', 'Kategori tidak ada atau tidak aktif di toko.'];
            }
            if ($category && $row['type'] !== null && ! $type) {
                $problems[] = ['type', 'Jenis tidak ada di kategori ini.'];
            }
            if (isset($products[$key]) && [$products[$key]['category_id'], $products[$key]['type_id']] !== [$category?->id, $type?->id]) {
                $problems[] = ['category', "Kategori atau jenis berbeda dari baris {$products[$key]['row']} untuk produk yang sama."];
            }
            if (is_int($row['stock']) && $row['stock'] > 0 && ! ($canStock && $hasWarehouse)) {
                $problems[] = ['stock', $canStock ? 'Gudang Malang tidak aktif, jadi stok belum bisa diisi.' : 'Akun Anda tidak boleh mengubah stok. Isi 0.'];
            }

            foreach ($problems as [$column, $message]) {
                $errors[] = ['row' => $number, 'column' => self::COLUMNS[$column], 'message' => $message];
            }

            $products[$key] ??= [
                'row' => $number, 'name' => $row['product'], 'category' => $category?->name_id, 'category_id' => $category?->id,
                'type' => $type?->name_id, 'type_id' => $type?->id, 'description' => null, 'badges' => [], 'variants' => [],
            ];
            $products[$key]['description'] ??= $row['description'];
            $products[$key]['badges'] = $products[$key]['badges'] ?: $this->badges($row);
            $products[$key]['variants'][] = $this->variantData($row) + ['stock' => $row['stock'], 'needs_approval' => is_int($row['stock']) && $row['stock'] > ApprovalService::STOCK_LIMIT];
        }

        return ['errors' => $errors, 'skipped' => $skipped, 'products' => array_values($products)];
    }

    /**
     * Menyimpan hasil plan() yang tanpa galat, seluruhnya atau tidak sama sekali.
     *
     * @param  list<array<string, mixed>>  $products
     * @return array{products: int, variants: int, pending: int}
     */
    public function save(array $products, User $actor): array
    {
        return DB::transaction(function () use ($products, $actor) {
            $warehouseId = (int) Warehouse::where('code', self::WAREHOUSE)->value('id');
            $variants = $pending = 0;

            foreach ($products as $row) {
                $product = $this->products->createProduct([
                    'name' => $row['name'], 'description' => $row['description'], 'product_category_id' => $row['category_id'], 'product_type_id' => $row['type_id'],
                ], $actor);
                if ($row['badges']) {
                    $this->products->updateProduct($product, ['badges' => $row['badges']], $actor);
                }

                foreach ($row['variants'] as $data) {
                    $variant = $this->products->createVariant($product, Arr::except($data, ['stock', 'needs_approval']), $actor);
                    $variants++;
                    if ($data['stock'] === 0) {
                        continue;
                    }
                    // D-186: stok di atas batas menunggu persetujuan orang kedua, sama seperti Ubah stok massal.
                    if ($this->approvals->holdStockSet($warehouseId, $variant, $data['stock'], self::STOCK_NOTE, $actor)) {
                        $pending++;
                    } else {
                        $this->inventory->setQuantity($warehouseId, $variant->id, $data['stock'], self::STOCK_NOTE, $actor);
                    }
                }
            }

            return ['products' => count($products), 'variants' => $variants, 'pending' => $pending];
        });
    }

    /** @return array<int, array<string, int|float|string|null>> nomor baris Excel => isi per kunci kolom */
    private function rows(string $path): array
    {
        $sheet = XlsxReader::sheet($path, self::SHEET, count(self::COLUMNS));
        $headers = array_values(self::COLUMNS);
        foreach ($headers as $index => $header) {
            if (mb_strtolower((string) ($sheet[1][$index] ?? '')) !== mb_strtolower($header)) {
                throw new \RuntimeException(sprintf('Judul kolom %s harus "%s". Pakai berkas isian produk tanpa mengubah judul atau urutan kolom.', chr(65 + $index), $header));
            }
        }
        unset($sheet[1]);

        if ($sheet === []) {
            throw new \RuntimeException('Lembar Produk masih kosong.');
        }
        if (count($sheet) > self::MAX_ROWS) {
            throw new \RuntimeException('Maksimal '.self::MAX_ROWS.' baris sekali unggah.');
        }

        $keys = array_keys(self::COLUMNS);

        return array_map(function (array $cells) use ($keys) {
            $row = [];
            foreach ($keys as $index => $key) {
                $value = $cells[$index] ?? null;
                $row[$key] = $value !== null && in_array($key, self::TEXT, true) ? (string) $value : $value;
            }

            return $row;
        }, $sheet);
    }

    /**
     * Aturan yang sama dengan form produk dan varian. Keunikan SKU diperiksa plan() supaya SKU lama dilewati, bukan galat.
     *
     * @param  array<string, int|float|string|null>  $row
     * @return list<array{string, string}>
     */
    private function validateRow(array $row): array
    {
        $product = new ProductRequest;
        $variant = new VariantRequest;
        $productRules = Arr::only($product->rules(), ['name', 'description', 'badges', 'badges.*']);
        $variantRules = Arr::only($variant->rules(), self::VARIANT);
        $variantRules['sku'] = array_values(array_filter($variantRules['sku'], fn ($rule) => ! $rule instanceof Unique));

        $problems = [];
        $checks = [
            [['name' => $row['product'], 'description' => $row['description'], 'badges' => $this->badges($row)], $productRules, $product->messages(), ['name' => 'product']],
            [$this->variantData($row), $variantRules, $variant->messages(), []],
            [Arr::only($row, ['category', 'stock']), ['category' => ['required'], 'stock' => ['required', 'integer', 'min:0', 'max:1000000']], [
                'category.required' => 'Kategori wajib dipilih.', 'stock.required' => 'Stok awal wajib diisi. Isi 0 bila belum ada.',
                'stock.integer' => 'Isi dengan angka bulat.', 'stock.min' => 'Stok tidak boleh minus.', 'stock.max' => 'Nilai terlalu besar.',
            ], []],
        ];
        foreach ($checks as [$data, $rules, $messages, $rename]) {
            foreach (Validator::make($data, $rules, $messages)->errors()->messages() as $field => $found) {
                $field = explode('.', $field)[0];
                $problems[] = [$rename[$field] ?? $field, $found[0]];
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, int|float|string|null>  $row
     * @return array<string, int|float|string|null>
     */
    private function variantData(array $row): array
    {
        $data = Arr::only($row, self::VARIANT);
        // Kolom database tidak menerima null; kosong berarti memakai bawaan.
        if ($data['max_order_quantity'] === null) {
            unset($data['max_order_quantity']);
        }

        return $data;
    }

    /**
     * @param  array<string, int|float|string|null>  $row
     * @return list<string>
     */
    private function badges(array $row): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $row['badges'])), fn (string $badge) => $badge !== ''));
    }
}
