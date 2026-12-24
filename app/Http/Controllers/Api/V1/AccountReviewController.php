<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductReviewPhoto;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Penilaian Saya (member): barang dari pesanan Selesai milik akun ini yang belum dinilai, dan ulasan yang sudah tayang.
 * Bintang otomatis yang belum dikonfirmasi (D-241) tetap di daftar belum dinilai, dengan `auto_rating`.
 * Ulasan yang disembunyikan admin tidak muncul di daftar mana pun (keputusan pemilik 12 Des 2026). Menilai tetap lewat
 * POST /api/v1/orders/{ref}/reviews, yang memeriksa kepemilikan pesanan.
 */
class AccountReviewController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        abort_if($request->user()->getRoleNames()->isNotEmpty(), 403);

        $done = $request->query('status') === 'done';
        $userId = $request->user()->id;

        // Halaman dibagi per pesanan, bukan per barang: semua barang satu pesanan dikirim dengan satu tombol.
        $match = fn ($query) => $query
            ->whereHas('variant', fn (Builder $variant) => $variant->whereHas('product'))
            ->when($done,
                fn ($item) => $item->whereHas('review', fn (Builder $review) => $review->where('is_published', true)),
                fn ($item) => $item->whereDoesntHave('review', fn (Builder $review) => $review->where('is_auto', false)));

        $page = Order::query()
            ->where('user_id', $userId)->where('status', Order::COMPLETED)
            ->whereHas('items', $match)
            ->with(['items' => fn ($query) => $match($query)->with(['order:id,public_ref,order_number', 'variant.product.images', 'review.photos'])->latest('id')])
            ->latest('id')
            ->paginate(10);

        return $this->success('Reviews retrieved.', [
            'items' => $page->getCollection()->flatMap(fn (Order $order) => $order->items)->map(fn (OrderItem $item) => [
                'ref' => $item->order->public_ref,
                'order_number' => $item->order->order_number,
                'sku' => $item->sku_snapshot,
                'path' => '/produk/'.strtolower($item->sku_snapshot),
                'product_name' => $item->product_name_snapshot,
                'variant_name' => $item->variant_name_snapshot,
                'photo' => ($path = $item->variant?->product?->images->first()?->path) ? '/storage/'.$path : null,
                'auto_rating' => $item->review?->is_auto ? $item->review->rating : null,
                'review' => $done && $item->review ? [
                    ...$item->review->only(['rating', 'body']),
                    'created_at' => $item->review->created_at?->toIso8601String(),
                    'photos' => $item->review->photos->map(fn (ProductReviewPhoto $photo) => $photo->present())->values(),
                ] : null,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}
