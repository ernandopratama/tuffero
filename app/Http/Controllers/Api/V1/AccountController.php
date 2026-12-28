<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\ChangeAccountPasswordRequest;
use App\Http\Requests\Account\UpdateAccountRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\User;
use App\Services\AccountCompletion;
use App\Services\ProfileService;
use App\Services\RefundService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Akun pelanggan yang sedang masuk (D-051). Staf memakai /admin/profile. Email dan WhatsApp tidak bisa diubah di sini sampai verifikasi ulang tersedia.
 */
class AccountController extends Controller
{
    /** Tab penyaring Pesanan Saya => status pesanan. */
    private const ORDER_FILTERS = [
        'pending' => [Order::PENDING_PAYMENT],
        'processing' => [Order::PAID, Order::PROCESSING, Order::AWAITING_APPROVAL],
        'shipped' => [Order::SHIPPED],
        'completed' => [Order::COMPLETED],
        'cancelled' => [Order::CANCELLED, Order::EXPIRED, Order::REJECTED, Order::REFUNDED],
    ];

    /** Barang yang tampil sebagai pratinjau di kartu pesanan. */
    private const PREVIEW_ITEMS = 2;

    use ApiResponse;

    public function __construct(private ProfileService $profiles, private AccountCompletion $completion, private RefundService $refunds) {}

    public function show(Request $request): JsonResponse
    {
        abort_if($request->user()->getRoleNames()->isNotEmpty(), 403);

        return $this->success('Account retrieved.', $this->present($request->user()));
    }

    public function update(UpdateAccountRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->profiles->update($user, ['name' => $request->validated('name'), 'email' => $user->email]);

        return $this->success('Account updated.', $this->present($user));
    }

    public function password(ChangeAccountPasswordRequest $request): JsonResponse
    {
        $this->profiles->changePassword($request->user(), $request->validated('password'), $request->session()->getId());

        return $this->success('Password changed.');
    }

    public function orders(Request $request): JsonResponse
    {
        abort_if($request->user()->getRoleNames()->isNotEmpty(), 403);

        $statuses = self::ORDER_FILTERS[$request->string('filter')->toString()] ?? null;

        $page = $request->user()->orders()->when($statuses, fn ($query) => $query->whereIn('status', $statuses))->withSum('items', 'quantity')->withCount(['items as unreviewed_count' => fn ($query) => $query->whereDoesntHave('review', fn ($review) => $review->where('is_auto', false))])->with(['cancellationRequests' => fn ($query) => $query->latest('id'), 'items.variant.product.images', 'refunds', 'shipment'])->latest('id')->paginate(10);

        return $this->success('Orders retrieved.', [
            'items' => $page->getCollection()->map(function (Order $order) {
                $refund = $this->refunds->requestState($order);

                return [
                    'public_ref' => $order->public_ref,
                    'order_number' => $order->order_number,
                    'status' => $order->status,
                    'total' => $order->total,
                    'item_count' => (int) $order->getAttribute('items_sum_quantity'),
                    // Pengajuan batal terakhir: `open` (diproses) atau `rejected`; selainnya null (disetujui sudah terlihat dari status pesanan).
                    'cancellation' => match ($order->cancellationRequests->first()?->status) {
                        'submitted', 'validated' => 'open',
                        'rejected' => 'rejected',
                        default => null,
                    },
                    // Tombol Nilai di Pesanan Saya: pesanan Selesai yang masih punya barang belum dinilai.
                    'can_review' => $order->status === Order::COMPLETED && (int) $order->getAttribute('unreviewed_count') > 0,
                    // Tombol Retur / Refund (D-250, D-282): open, waiting, opened, claimed, closed, atau null. Email pemesan hanya untuk mengisi form milik akun ini.
                    'refund_state' => $refund,
                    'refund_contact' => in_array($refund, ['open', 'waiting', 'opened'], true) ? $order->customer_email : null,
                    // Lencana retur/refund di kartu: laporan ke CS yang masih jalan, atau pengajuan terakhir.
                    'refund_badge' => $this->refundBadge($order, $refund),
                    'preview' => $order->items->take(self::PREVIEW_ITEMS)->map(fn (OrderItem $item) => [
                        'name' => $item->product_name_snapshot,
                        'variant' => $item->variant_name_snapshot,
                        'quantity' => $item->quantity,
                        'photo' => ($path = $item->variant?->product?->images->first()?->path) ? '/storage/'.$path : null,
                    ])->values(),
                    'more_count' => max(0, $order->items->count() - self::PREVIEW_ITEMS),
                    // Beli Lagi: batal/kedaluwarsa, atau selesai yang sudah tidak bisa dinilai dan tidak bisa diajukan refund/retur.
                    'can_reorder' => in_array($order->status, [Order::CANCELLED, Order::EXPIRED], true)
                        || ($order->status === Order::COMPLETED && $order->unreviewed_count === 0 && ! in_array($refund, ['open', 'waiting', 'opened'], true)),
                    'created_at' => $order->created_at->toIso8601String(),
                ];
            })->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    private function refundBadge(Order $order, ?string $state): ?string
    {
        if ($state === 'waiting' || $state === 'opened') {
            return $state;
        }

        return match ($order->refunds->where('status', '!=', Refund::CANCELLED)->sortByDesc('id')->first()?->status) {
            Refund::AWAITING_EVIDENCE => 'action',
            Refund::SUBMITTED, Refund::UNDER_REVIEW, Refund::APPROVED => 'process',
            Refund::REFUNDED => 'done',
            Refund::REJECTED => 'rejected',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->email_verified_at !== null,
            'phone' => $user->phone,
            'phone_verified' => $user->phone_verified_at !== null,
            'has_password' => $user->has_password,
            'completion' => $this->completion->status($user),
        ];
    }
}
