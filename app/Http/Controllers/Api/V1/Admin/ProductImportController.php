<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\ProductImportService;
use App\Traits\ApiResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProductImportController extends Controller
{
    use ApiResponse;

    /**
     * Unggah Excel produk (D-242). Tanpa `confirm` hanya memeriksa; dengan `confirm` berkas yang sama diperiksa ulang lalu disimpan,
     * jadi server tidak menyimpan berkas dan tidak mempercayai hasil pemeriksaan dari browser.
     */
    public function __invoke(Request $request, ProductImportService $import): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx', 'max:2048'],
            'confirm' => ['sometimes', 'boolean'],
        ], [
            'file.required' => 'Pilih berkas Excel dulu.',
            'file.uploaded' => 'Berkas gagal diunggah. Ukuran maksimal 2 MB.',
            'file.extensions' => 'Berkas harus Excel (.xlsx).',
            'file.max' => 'Ukuran berkas maksimal 2 MB.',
        ]);

        try {
            $plan = $import->plan($data['file']->getRealPath(), $request->user());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        if (! $request->boolean('confirm')) {
            return $this->success('Import checked.', [...$plan, 'products' => array_map($this->preview(...), $plan['products'])]);
        }
        if ($plan['errors'] !== [] || $plan['products'] === []) {
            throw ValidationException::withMessages(['file' => $plan['errors'] !== [] ? 'Masih ada baris yang salah. Periksa berkasnya lagi.' : 'Tidak ada produk baru untuk disimpan.']);
        }

        try {
            return $this->success('Products imported.', $import->save($plan['products'], $request->user()) + ['skipped' => count($plan['skipped'])], 201);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['file' => 'SKU baru saja dipakai orang lain. Periksa berkasnya lagi.']);
        }
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private function preview(array $product): array
    {
        return [
            'name' => $product['name'], 'category' => $product['category'], 'type' => $product['type'],
            'variants' => array_map(fn (array $variant) => [
                'sku' => $variant['sku'], 'name' => $variant['name'], 'price' => $variant['price'], 'stock' => $variant['stock'], 'needs_approval' => $variant['needs_approval'],
            ], $product['variants']),
        ];
    }
}
