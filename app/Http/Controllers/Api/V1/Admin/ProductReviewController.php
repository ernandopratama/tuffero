<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ProductReviewRequest;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductReview;
use App\Services\ProductReviewService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ulasan produk dari pembeli. Semua peran bisa melihat (product_reviews.view); sembunyikan dan tampilkan Admin Toko dan Super Admin
 * (product_reviews.moderate); tambah, ubah, hapus hanya Super Admin (product_reviews.manage).
 */
class ProductReviewController extends Controller
{
    use ApiResponse;

    private const FIELDS = ['author_name', 'rating', 'body', 'is_published', 'is_auto', 'created_at'];

    /** @return array<string, mixed> */
    private function present(ProductReview $review): array
    {
        return ['id' => $review->public_id, ...$review->only(self::FIELDS), 'product_id' => $review->product?->public_id, 'product_name' => $review->product?->name, 'from_order' => $review->order_item_id !== null, 'photos' => $review->photos->map->present()->values()];
    }

    public function index(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();

        $page = ProductReview::with('product:id,public_id,name', 'photos')
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('author_name', 'like', "%{$search}%")
                ->orWhere('body', 'like', "%{$search}%")
                ->orWhereHas('product', fn ($product) => $product->where('name', 'like', "%{$search}%"))))
            ->when(in_array($request->query('rating'), ['1', '2', '3', '4', '5'], true), fn ($query) => $query->where('rating', (int) $request->query('rating')))
            // `auto` = bintang otomatis yang belum dikonfirmasi pelanggan (D-241), dipisah dari ulasan yang disembunyikan staf.
            ->when($request->query('is_published') === 'auto', fn ($query) => $query->where('is_auto', true))
            ->when(! in_array($request->query('is_published'), [null, '', 'auto'], true), fn ($query) => $query->where('is_auto', false)->where('is_published', $request->boolean('is_published')))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->success('Product reviews retrieved.', [
            'items' => $page->getCollection()->map(fn (ProductReview $review) => $this->present($review))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Penilaian otomatis baru boleh tayang setelah dikirim pelanggannya sendiri (D-241); staf tidak bisa menayangkan, mengubah, atau menghapusnya. */
    private function refuseAuto(ProductReview $review): void
    {
        if ($review->is_auto) {
            throw ValidationException::withMessages(['review' => 'Penilaian otomatis ini belum dikonfirmasi pelanggan, jadi belum bisa diubah.']);
        }
    }

    public function store(ProductReviewRequest $request): JsonResponse
    {
        $review = DB::transaction(function () use ($request) {
            // Produk dipilih lewat ID publik; disimpan sebagai foreign key angka.
            $review = new ProductReview($request->safe()->except('product_id'));
            $review->product_id = (int) Product::where('public_id', $request->validated('product_id'))->value('id');
            $review->save();
            $review->refresh();
            AuditLog::record('product_review.created', $review, ['product_id' => $review->product_id, 'rating' => $review->rating], $request->user()->id);

            return $review;
        });

        return $this->success('Product review created.', $this->present($review), 201);
    }

    public function update(ProductReviewRequest $request, ProductReview $productReview): JsonResponse
    {
        $this->refuseAuto($productReview);
        DB::transaction(fn () => AuditLog::saveWithAudit($productReview, $request->validated(), 'product_review.updated', $request->user()));

        return $this->success('Product review updated.', $this->present($productReview->refresh()));
    }

    /** Sembunyikan atau tampilkan lagi; isi ulasan tidak berubah. */
    public function visibility(Request $request, ProductReview $productReview): JsonResponse
    {
        $this->refuseAuto($productReview);
        $published = (bool) $request->validate(['is_published' => ['required', 'boolean']])['is_published'];

        if ($productReview->is_published !== $published) {
            DB::transaction(function () use ($request, $productReview, $published) {
                $productReview->update(['is_published' => $published]);
                AuditLog::record($published ? 'product_review.shown' : 'product_review.hidden', $productReview, ['product_id' => $productReview->product_id, 'rating' => $productReview->rating], $request->user()->id);
            });
        }

        return $this->success('Product review visibility updated.', $this->present($productReview->refresh()));
    }

    public function destroy(Request $request, ProductReview $productReview, ProductReviewService $reviews): JsonResponse
    {
        $this->refuseAuto($productReview);
        $reviews->delete($productReview, $request->user());

        return $this->success('Product review deleted.');
    }
}
