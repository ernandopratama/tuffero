<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use ZipArchive;

/** Unggah Excel produk (D-242): periksa dulu, simpan sebagai draf, tidak pernah mengubah produk lama. */
class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = [
        'Nama produk', 'Kategori', 'Jenis', 'Deskripsi', 'Lencana', 'Nama varian', 'SKU', 'Harga jual (Rp)', 'Harga normal (Rp)', 'Berat paket (g)',
        'Panjang (cm)', 'Lebar (cm)', 'Tinggi (cm)', 'Berat bersih (g)', 'Umur simpan (hari)', 'Batas beli per pesanan', 'Batas stok menipis', 'Stok awal Malang', 'Cek',
    ];

    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function staff(string $role = 'store-admin', array $attributes = []): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now(), ...$attributes]);
        $user->assignRole($role);

        return $user;
    }

    /** @param array<string, mixed> $overrides judul kolom => nilai */
    private function row(array $overrides = []): array
    {
        return array_values([...array_fill_keys(self::HEADERS, null), 'Nama produk' => 'Nastar Uji', 'Kategori' => 'Nastar', 'Jenis' => 'Sultan',
            'Nama varian' => '500 g', 'SKU' => 'UJI-01', 'Harga jual (Rp)' => 144000, 'Harga normal (Rp)' => 150000, 'Berat paket (g)' => 500,
            'Stok awal Malang' => 10, 'Cek' => 'Lengkap', ...$overrides]);
    }

    /** @param list<list<mixed>> $rows */
    private function xlsx(array $rows, array $headers = self::HEADERS, string $sheet = 'Produk', string $prolog = ''): UploadedFile
    {
        $xml = '';
        foreach ([$headers, ...$rows] as $r => $cells) {
            $xml .= '<row r="'.($r + 1).'">';
            foreach ($cells as $c => $value) {
                $ref = chr(65 + $c).($r + 1);
                $xml .= match (true) {
                    $value === null => '<c r="'.$ref.'"/>',
                    is_string($value) => '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>',
                    default => '<c r="'.$ref.'"><v>'.$value.'</v></c>',
                };
            }
            $xml .= '</row>';
        }

        $path = tempnam(sys_get_temp_dir(), 'imp');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="'.self::NS.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$sheet.'" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $prolog.'<worksheet xmlns="'.self::NS.'"><sheetData>'.$xml.'</sheetData></worksheet>');
        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return UploadedFile::fake()->createWithContent('produk.xlsx', $content);
    }

    private function import(UploadedFile $file, bool $confirm = false, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->staff())->post('/api/v1/admin/products/import', ['file' => $file, ...($confirm ? ['confirm' => '1'] : [])], ['Accept' => 'application/json']);
    }

    public function test_check_saves_nothing_and_confirm_creates_drafts_with_variants_and_stock(): void
    {
        $rows = [
            $this->row(['Deskripsi' => 'Nastar & selai', 'Lencana' => 'Terlaris, Baru']),
            $this->row(['Nama varian' => '1 kg', 'SKU' => 'UJI-02', 'Harga jual (Rp)' => 280000, 'Harga normal (Rp)' => null, 'Batas beli per pesanan' => 5, 'Stok awal Malang' => 0]),
        ];

        $this->import($this->xlsx($rows))->assertOk()
            ->assertJsonPath('data.errors', [])
            ->assertJsonPath('data.products.0.name', 'Nastar Uji')
            ->assertJsonPath('data.products.0.variants.1.sku', 'UJI-02')
            ->assertJsonMissingPath('data.products.0.category_id');
        $this->assertSame(0, Product::count());

        $this->import($this->xlsx($rows), true)->assertCreated()->assertJsonPath('data.products', 1)->assertJsonPath('data.variants', 2)->assertJsonPath('data.pending', 0);

        $product = Product::with('variants', 'category', 'type')->sole();
        $this->assertFalse($product->is_published);
        $this->assertSame(['Nastar & selai', ['Terlaris', 'Baru'], 'Nastar', 'Sultan'], [$product->description, $product->badges, $product->category->name_id, $product->type->name_id]);
        $this->assertSame([144000, 280000], $product->variants->sortBy('id')->pluck('price')->all());
        $this->assertSame([50, 5], $product->variants->sortBy('id')->pluck('max_order_quantity')->map(intval(...))->all());
        $stock = InventoryStock::sole();
        $this->assertSame(10, $stock->quantity);
        $this->assertSame('Stok awal (impor Excel)', $stock->movements()->sole()->note);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.created']);
    }

    public function test_one_bad_row_blocks_the_whole_file_and_names_the_cell(): void
    {
        $rows = [
            $this->row(),
            $this->row(['Nama produk' => 'Lain', 'SKU' => 'uji-01', 'Harga jual (Rp)' => '144.000', 'Harga normal (Rp)' => null, 'Stok awal Malang' => null]),
            $this->row(['Nama produk' => 'Salah', 'SKU' => 'UJI 03', 'Kategori' => 'Kue Kering', 'Harga normal (Rp)' => 1000, 'Berat paket (g)' => 0.5]),
            $this->row(['SKU' => 'UJI-04', 'Jenis' => 'Classic']),
            $this->row(['Nama produk' => 'Jenis', 'SKU' => 'UJI-05', 'Jenis' => 'Mini']),
        ];

        $errors = collect($this->import($this->xlsx($rows))->assertOk()->json('data.errors'))->map(fn ($e) => "{$e['row']} {$e['column']}")->all();
        $this->assertEqualsCanonicalizing([
            '3 Harga jual (Rp)', '3 Stok awal Malang', '3 SKU', '4 SKU', '4 Harga normal (Rp)', '4 Berat paket (g)', '4 Kategori', '5 Kategori', '6 Jenis',
        ], $errors);

        $this->import($this->xlsx($rows), true)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame(0, Product::count());
    }

    public function test_existing_sku_and_product_are_skipped_and_never_changed(): void
    {
        $old = Product::create(['name' => 'Nastar Lama', 'slug' => 'nastar-lama', 'is_published' => true]);
        $old->variants()->create(['sku' => 'LAMA-01', 'name' => 'Standar', 'price' => 100000, 'weight_gram' => 500]);
        $gone = Product::create(['name' => 'Dihapus', 'slug' => 'dihapus']);
        $gone->variants()->create(['sku' => 'HAPUS-01', 'name' => 'Standar', 'price' => 100000, 'weight_gram' => 500]);
        $gone->delete();

        $rows = [
            $this->row(['SKU' => 'LAMA-01', 'Harga jual (Rp)' => 1]),
            $this->row(['Nama produk' => 'Nastar Lama', 'SKU' => 'BARU-02']),
            $this->row(['Nama produk' => 'Dihapus', 'SKU' => 'HAPUS-01']),
            $this->row(),
        ];
        $response = $this->import($this->xlsx($rows), true)->assertCreated()->assertJsonPath('data.products', 1)->assertJsonPath('data.skipped', 3);
        $response->assertJsonPath('data.variants', 1);
        $this->assertSame(100000, ProductVariant::where('sku', 'LAMA-01')->value('price'));
        $this->assertSame(1, $old->variants()->count());

        // Berkas yang sama diunggah lagi: tidak ada yang baru.
        $this->import($this->xlsx($rows), true)->assertUnprocessable()->assertJsonPath('errors.file.0', 'Tidak ada produk baru untuk disimpan.');
    }

    public function test_stock_above_the_limit_waits_for_a_second_person(): void
    {
        $file = fn () => $this->xlsx([$this->row(['Stok awal Malang' => 51])]);
        $this->import($file())->assertOk()->assertJsonPath('data.products.0.variants.0.needs_approval', true);
        $this->import($file(), true)->assertCreated()->assertJsonPath('data.pending', 1);

        $this->assertSame(1, ProductVariant::count());
        $this->assertSame(0, (int) InventoryStock::sum('quantity'));
        $this->assertSame('stock_set', ApprovalRequest::sole()->type);
    }

    public function test_only_staff_who_manage_products_can_import(): void
    {
        foreach (['owner', 'customer-service', 'warehouse', 'marketing'] as $role) {
            $this->import($this->xlsx([$this->row()]), true, $this->staff($role))->assertForbidden();
        }
        $this->import($this->xlsx([$this->row()]), true, $this->staff('store-admin', ['mfa_totp_confirmed_at' => null]))->assertForbidden();
        $this->assertSame(0, Product::count());
    }

    public function test_unreadable_files_get_a_clear_message(): void
    {
        $tooMany = array_map(fn (int $i) => $this->row(['SKU' => "UJI-{$i}"]), range(1, 301));
        $cases = [
            'bukan Excel' => [UploadedFile::fake()->createWithContent('produk.xlsx', 'bukan zip'), 'tidak bisa dibuka'],
            'ekstensi lain' => [UploadedFile::fake()->createWithContent('produk.csv', 'a,b'), 'harus Excel'],
            'lembar lain' => [$this->xlsx([$this->row()], sheet: 'Sheet1'), 'tidak ditemukan'],
            'judul diubah' => [$this->xlsx([$this->row()], ['Produk', ...array_slice(self::HEADERS, 1)]), 'Judul kolom A'],
            'kosong' => [$this->xlsx([array_fill(0, 19, null)]), 'masih kosong'],
            'terlalu banyak' => [$this->xlsx($tooMany), 'Maksimal 300 baris'],
            'entitas XML' => [$this->xlsx([$this->row()], prolog: '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>'), 'bukan Excel'],
        ];
        $user = $this->staff();
        foreach ($cases as $name => [$file, $message]) {
            $this->assertStringContainsString($message, (string) $this->import($file, false, $user)->assertUnprocessable()->json('errors.file.0'), $name);
        }
    }
}
