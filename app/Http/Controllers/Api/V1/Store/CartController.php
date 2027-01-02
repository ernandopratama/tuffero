<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\CartService;
use App\Services\SiteLock;
use App\Services\VisitorTracker;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class CartController extends Controller
{
    use ApiResponse;

    public function __construct(private VisitorTracker $tracker) {}

    public function show(CartService $cart): JsonResponse
    {
        return $this->respond($cart);
    }

    public function store(Request $request, CartService $cart): JsonResponse
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:64'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.CartService::MAX_QUANTITY],
        ]);

        $sellable = ProductVariant::where('sku', $validated['sku'])
            ->where('is_active', true)
            ->whereHas('product', fn ($query) => $query->forSale())
            ->exists();

        if (! $sellable) {
            throw ValidationException::withMessages(['sku' => 'unavailable']);
        }

        $cart->add($validated['sku'], $validated['quantity']);
        $this->track(fn () => $this->tracker->event($request, 'cart_add'));

        return $this->respond($cart, $request);
    }

    /**
     * Pesan ulang dari pesanan milik sendiri: browser hanya mengirim id pesanan. Barang, jumlah, harga, dan stok dibaca server
     * saat ini; yang tidak dijual atau habis dilewati dan disebutkan.
     */
    public function reorder(Request $request, string $ref, CartService $cart): JsonResponse
    {
        abort_if($request->user()->roles()->exists(), 403);

        $order = $request->user()->orders()->with('items.variant.product')->where('public_ref', $ref)
            ->whereIn('status', [Order::COMPLETED, Order::CANCELLED, Order::EXPIRED])->firstOrFail();

        $stock = InventoryStock::availableByVariant($order->items->pluck('product_variant_id')->filter());
        $inCart = array_column($cart->summary()['items'], 'quantity', 'sku');
        $added = 0;
        $issues = [];

        foreach ($order->items as $item) {
            $variant = $item->variant;
            $sellable = $variant && $variant->is_active && $variant->product?->isForSale();
            $have = $sellable ? ($inCart[$variant->sku] ?? 0) : 0;
            $available = $sellable ? (int) ($stock[$variant->id] ?? 0) : 0;
            $quantity = $sellable ? min($item->quantity, $variant->max_order_quantity - $have, $available - $have) : 0;

            if ($quantity > 0) {
                $cart->add($variant->sku, $quantity);
                $inCart[$variant->sku] = $have + $quantity;
                $added++;
            }

            if ($quantity < $item->quantity) {
                $issues[] = ['name' => $item->product_name_snapshot, 'reason' => match (true) {
                    ! $sellable => 'unavailable',
                    $quantity > 0 => 'reduced',
                    $available < 1 => 'out_of_stock',
                    default => 'limit',
                }];
            }
        }

        if ($added) {
            $this->track(fn () => $this->tracker->event($request, 'cart_add'));
        }

        return $this->respond($cart, $request, ['reorder' => ['added' => $added, 'total' => $order->items->count(), 'issues' => $issues]]);
    }

    public function update(Request $request, string $sku, CartService $cart): JsonResponse
    {
        $validated = $request->validate(['quantity' => ['required', 'integer', 'min:1', 'max:'.CartService::MAX_QUANTITY]]);

        $cart->set($sku, $validated['quantity']);

        return $this->respond($cart, $request);
    }

    public function select(Request $request, CartService $cart): JsonResponse
    {
        $validated = $request->validate([
            'skus' => ['present', 'array', 'max:200'],
            'skus.*' => ['string', 'max:64'],
        ]);

        $cart->select($validated['skus']);

        return $this->respond($cart);
    }

    public function destroy(Request $request, string $sku, CartService $cart): JsonResponse
    {
        $cart->remove($sku);

        return $this->respond($cart, $request);
    }

    /** Statistik pengunjung (D-184) tidak boleh menggagalkan keranjang. */
    private function track(callable $write): void
    {
        try {
            $write();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** `$request` diisi bila keranjang berubah: salinan keranjang pelanggan yang masuk ikut diperbarui. */
    private function respond(CartService $cart, ?Request $request = null, array $extra = []): JsonResponse
    {
        $summary = $cart->summary();

        if ($request) {
            $this->track(fn () => $this->tracker->snapshotCart($request->user(), $summary));
        }

        // D-305: selama kunci pemesanan menyala, harga dan kekurangan stok tidak dikirim ke pengunjung biasa.
        if (SiteLock::ordersLocked(request())) {
            $summary = [...$summary, 'subtotal' => null, 'saving' => 0, 'can_checkout' => false, 'items' => array_map(fn (array $item) => [
                ...$item, 'price' => null, 'normal' => null, 'compare_at_price' => null, 'line_total' => null,
                'issue' => $item['issue'] === 'insufficient_stock' ? null : $item['issue'],
            ], $summary['items'])];
        }

        return $this->success('Cart retrieved.', [
            ...$summary,
            ...$extra,
            'count' => array_sum(array_column($summary['items'], 'quantity')),
            'items' => array_map(fn (array $item) => [
                ...array_diff_key($item, ['variant_id' => 1, 'available' => 1, 'photo' => 1]),
                'photo' => $item['photo'] ? '/storage/'.$item['photo'] : null,
                // Jumlah stok hanya dibuka saat pembeli perlu mengurangi pesanannya.
                'available' => $item['issue'] === 'insufficient_stock' ? $item['available'] : null,
            ], $summary['items']),
        ]);
    }
}
