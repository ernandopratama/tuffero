<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Refund;
use App\Models\Warehouse;
use App\Services\CancellationService;
use App\Services\CustomerNotifier;
use App\Services\OrderHoldService;
use App\Services\OrderStatusService;
use App\Services\RepeatOrderService;
use App\Services\RevenueService;
use App\Support\Impersonation;
use App\Support\WaybillQr;
use App\Traits\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class OrderController extends Controller
{
    use ApiResponse;

    private const WEBSITE = 'https://tuffero.com';

    private const COURIERS = ['jnt', 'sicepat'];

    /** Daftar ambil dan cetak resi massal dibatasi supaya satu permintaan tidak membengkak. */
    public const BULK_LIMIT = 50;

    /** Tab daftar pesanan: tiap status masuk tepat satu tab, jadi jumlah semua tab sama dengan "Semua". */
    private const STATUS_GROUPS = [
        'unpaid' => [Order::AWAITING_APPROVAL, Order::PENDING_PAYMENT],
        'to_ship' => [Order::PAID, Order::PROCESSING],
        'shipped' => [Order::SHIPPED],
        'completed' => [Order::COMPLETED],
        'cancelled' => [Order::REJECTED, Order::EXPIRED, Order::CANCELLED, Order::REFUNDED],
    ];

    /** Pengajuan yang ditandai di daftar pesanan; yang dibatalkan tidak. */
    private const REFUND_BADGE = [...Refund::ACTIVE, Refund::REFUNDED, Refund::REJECTED];

    /**
     * Resi Biteship massal (D-228): browser mengirim per 2 pesanan. Satu order Biteship bisa butuh sampai 25 detik (sambung 5 + tunggu 20),
     * jadi satu permintaan paling lama sekitar 50 detik, di bawah batas baca umum web server 60 detik.
     */
    public const BULK_ARRANGE_LIMIT = 2;

    public function index(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();
        $status = $request->string('status')->trim()->toString();
        $payment = $request->string('payment_status')->trim()->toString();
        $review = $request->user()->can('orders.review_alert');
        // Badge dan filter refund/retur (D-269): tanpa izin ini datanya tidak dikirim dan filternya diabaikan.
        $canRefund = $request->user()->can('refunds.view');
        $refundStatuses = $canRefund ? (['active' => Refund::ACTIVE, 'all' => self::REFUND_BADGE][$request->string('refund')->toString()] ?? null) : null;

        $group = self::STATUS_GROUPS[$request->string('group')->toString()] ?? null;

        // Filter selain tab: dipakai juga untuk hitungan tiap tab, jadi angkanya selalu cocok dengan isi tab.
        $base = Order::query()
            ->when($review && $request->query('review') === 'pending', fn ($query) => $query->awaitingReview())
            ->when($payment !== '', fn ($query) => $query->where('payment_status', $payment))
            ->when($refundStatuses !== null, fn ($query) => $query->whereHas('refunds', fn ($refund) => $refund->whereIn('status', $refundStatuses)))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('order_number', 'like', "%{$search}%")
                ->orWhere('customer_name', 'like', "%{$search}%")
                ->orWhere('customer_email', 'like', "%{$search}%")
                ->orWhere('customer_phone', 'like', "%{$search}%")));
        $byStatus = (clone $base)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $counts = ['all' => (int) $byStatus->sum()];
        foreach (self::STATUS_GROUPS as $key => $statuses) {
            $counts[$key] = (int) $byStatus->only($statuses)->sum();
        }

        $page = $base->with('shipment:id,order_id,provider,status,waybill_id', 'reviewer:id,name', 'items.variant.product.images')->withHold()
            ->when($canRefund, fn ($query) => $query->with([
                'refunds' => fn ($refund) => $refund->select('id', 'order_id', 'refund_number', 'status', 'customer_choice', 'refund_method', 'goods_back_required', 'goods_waived_at')->whereIn('status', self::REFUND_BADGE)->latest('id'),
                'refunds.returnShipment:id,refund_id,received_condition',
            ]))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($group !== null, fn ($query) => $query->whereIn('status', $group))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));
        $repeat = RepeatOrderService::counts($page->getCollection()->pluck('customer_phone'));
        $repeatThreshold = RepeatOrderService::threshold();

        return $this->success('Orders retrieved.', [
            'items' => collect($page->items())->map(fn (Order $order) => [
                'id' => $order->public_ref,
                // Kolom Produk dan Pengiriman ala Seller Center.
                'products' => $order->items->map(fn ($item) => [
                    'name' => $item->product_name_snapshot,
                    'variant' => $item->variant_name_snapshot,
                    'quantity' => $item->quantity,
                    'image' => ($image = $item->variant?->product?->images->first()) ? '/storage/'.$image->path : null,
                ])->values(),
                'courier' => $order->shipping_courier,
                'service' => $order->shipping_service,
                'provider' => $order->shipment?->provider,
                ...$order->only(['order_number', 'customer_name', 'status', 'payment_status', 'shipping_status', 'total', 'created_at']),
                ...RepeatOrderService::present($order->customer_phone, $repeat, $repeatThreshold),
                // Status paket dari Biteship (webhook); null bila belum ada pengiriman atau resi manual.
                'carrier_status' => $order->shipment?->provider === 'biteship' ? $order->shipment->status : null,
                // Tombol Cetak Resi di daftar: hanya tampil bila resi sudah ada.
                'waybill_id' => $order->shipment?->waybill_id,
                ...$this->presentReview($order, $review),
                ...($canRefund ? ['refund' => $this->presentRefund($order)] : []),
                // Penanda baris Hold (pengajuan batal terbuka atau hold manual). Tidak ada tombol di tabel.
                'hold' => $order->hold(),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'counts' => $counts],
        ]);
    }

    /**
     * Satu badge per pesanan: pengajuan terbaru yang masih berjalan, atau yang terbaru bila semua sudah selesai. Tanpa nominal, alasan, dan kontak.
     *
     * @return array{number: string, status: string, choice: string, method: string|null, goods: string|null, others: int}|null
     */
    private function presentRefund(Order $order): ?array
    {
        $refund = $order->refunds->first(fn (Refund $refund) => in_array($refund->status, Refund::ACTIVE, true)) ?? $order->refunds->first();

        return $refund ? [
            'number' => $refund->refund_number,
            'status' => $refund->status,
            'choice' => $refund->customer_choice,
            'method' => $refund->refund_method,
            'goods' => $refund->goodsStage(),
            'others' => $order->refunds->count() - 1,
        ] : null;
    }

    /**
     * Tanda tinjau (D-132) hanya untuk Admin Toko, Pemilik, dan Super Admin (`orders.review_alert`).
     *
     * @return array<string, mixed>
     */
    private function presentReview(Order $order, bool $visible): array
    {
        if (! $visible || $order->review_due_at === null) {
            return [];
        }

        return [
            'review' => [
                'due_at' => $order->review_due_at,
                'reviewed_at' => $order->reviewed_at,
                'reviewer' => $order->reviewed_at ? Impersonation::actorName($order->reviewer, $order, ['order.approved', 'order.rejected', 'order.reviewed']) : null,
                'note' => $order->review_note,
                'pending' => $order->reviewed_at === null && ! in_array($order->status, [Order::EXPIRED, Order::CANCELLED, Order::REJECTED, Order::REFUNDED], true),
            ],
        ];
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $order->load(['items', 'shipment', 'histories.actor:id,name', 'cancellationRequests', 'reviewer:id,name', 'holder:id,name']);
        $hold = $order->hold();

        return $this->success('Order retrieved.', [
            'id' => $order->public_ref,
            ...$order->only([
                'order_number', 'status', 'payment_status', 'shipping_status', 'customer_name', 'customer_email', 'customer_phone',
                'shipping_address', 'shipping_courier', 'shipping_service', 'subtotal', 'discount_total', 'shipping_fee', 'shipping_discount', 'shipping_voucher_code', 'total',
                'expires_at', 'paid_at', 'cancelled_at', 'created_at',
            ]),
            'items' => $order->items->map($this->presentItem(...)),
            'waybill_id' => $order->shipment?->waybill_id,
            'shipment' => $order->shipment?->only(['provider', 'status', 'courier_code', 'service_code', 'waybill_id', 'note', 'shipped_at', 'delivered_at', 'updated_at']),
            'driver' => $order->shipment?->visibleDriver(),
            // Foto bukti terima kurir (D-234), disajikan lewat rute admin; berkasnya di disk privat.
            'delivery_proofs' => collect((array) $order->shipment?->delivery_proofs)->keys()->map(fn (int $i) => url("/api/v1/admin/orders/{$order->public_ref}/delivery-proofs/{$i}"))->all(),
            'histories' => $order->histories->sortBy('id')->values()->map(fn (OrderStatusHistory $history) => [
                'status_type' => $history->status_type,
                'from_status' => $history->from_status,
                'to_status' => $history->to_status,
                'source' => $history->source,
                'actor' => $history->actorLabel(),
                'reason' => $history->reason,
                'created_at' => $history->created_at,
            ]),
            'cancellations' => $order->cancellationRequests->map->only(['request_number', 'status', 'reason', 'created_at']),
            'hold' => $hold ? [...$hold, 'reason' => $order->hold_reason, 'held_at' => $order->held_at, 'held_by' => $order->holder?->name] : null,
            ...RepeatOrderService::present($order->customer_phone, RepeatOrderService::counts([$order->customer_phone])),
            ...$this->presentReview($order, $request->user()->can('orders.review_alert')),
            // Rincian keuangan (biaya Midtrans, ongkir ke kurir, laba kotor) hanya untuk pemegang laporan lengkap (Pemilik, Super Admin).
            'finance' => $request->user()->can('reports.view') ? app(RevenueService::class)->orderBreakdown($order) : null,
        ]);
    }

    /**
     * Data pengemasan: tanpa harga, pembayaran, dan email (D-041).
     */
    public function fulfillment(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();
        $status = $request->string('status')->trim()->toString();
        $courier = $request->string('courier')->trim()->toString();
        $waybill = $request->string('waybill')->trim()->toString();
        $newestFirst = $request->query('sort') === 'newest';

        $page = Order::with(['items', 'shipment'])->withHold()
            ->whereIn('status', [Order::PAID, Order::PROCESSING])
            ->when(in_array($status, [Order::PAID, Order::PROCESSING], true), fn ($query) => $query->where('status', $status))
            ->when(in_array($courier, self::COURIERS, true), fn ($query) => $query->where('shipping_courier', $courier))
            ->when($waybill === 'with', fn ($query) => $query->whereHas('shipment', fn ($shipment) => $shipment->whereNotNull('waybill_id')))
            ->when($waybill === 'without', fn ($query) => $query->whereDoesntHave('shipment', fn ($shipment) => $shipment->whereNotNull('waybill_id')))
            ->when($search !== '', fn ($query) => $query->where('order_number', 'like', "%{$search}%"))
            ->orderBy('paid_at', $newestFirst ? 'desc' : 'asc')
            ->orderBy('id', $newestFirst ? 'desc' : 'asc')
            ->paginate($this->perPage($request));

        return $this->paged('Fulfillment retrieved.', $page, fn (Order $order) => [
            'id' => $order->public_ref,
            ...$order->only(['order_number', 'status', 'shipping_status', 'shipping_address', 'shipping_courier', 'shipping_service', 'paid_at']),
            'waybill_id' => $order->shipment?->waybill_id,
            'shipment' => $order->shipment?->only(['provider', 'status', 'waybill_id', 'note']),
            // Gudang: pesanan ditahan jangan dikemas atau dikirim dulu.
            'hold' => $order->hold(),
            'items' => $order->items->map(fn (OrderItem $item) => [
                'sku' => $item->sku_snapshot,
                'product_name' => $item->product_name_snapshot,
                'variant_name' => $item->variant_name_snapshot,
                'quantity' => $item->quantity,
            ]),
        ]);
    }

    /** Hold manual: Admin Toko dan Super Admin (`orders.hold_manage`). Pemilik hanya melihat. */
    public function hold(Request $request, Order $order, OrderHoldService $holds): JsonResponse
    {
        $holds->hold($order, $this->holdReason($request), $request->user());

        return $this->success('Order held.');
    }

    /** Lepas hold; hold dari pengajuan batal hanya Super Admin dan pengajuannya ikut ditutup (diperiksa di OrderHoldService). */
    public function releaseHold(Request $request, Order $order, OrderHoldService $holds): JsonResponse
    {
        $holds->release($order, $this->holdReason($request), $request->user());

        return $this->success('Hold released.');
    }

    private function holdReason(Request $request): string
    {
        return trim($request->validate(
            ['reason' => ['required', 'string', 'max:500']],
            ['reason.required' => 'Alasan wajib diisi.', 'reason.max' => 'Alasan maksimal 500 karakter.'],
        )['reason']);
    }

    /**
     * Rekap barang yang harus diambil dari rak untuk beberapa pesanan sekaligus. Hanya pesanan terbayar atau diproses;
     * tanpa harga, pembayaran, atau data pembeli (gudang tidak membutuhkannya untuk mengambil barang).
     */
    public function pickList(Request $request): JsonResponse
    {
        // ?ids=1,2,3; bentuk lain (misalnya ids[]=1) dianggap kosong, bukan galat server.
        $raw = $request->query('ids');
        $ids = collect(is_string($raw) ? explode(',', $raw) : [])
            ->map(fn (string $id) => trim($id))->filter(fn (string $id) => Str::isUuid($id))->unique()->values();

        if ($ids->isEmpty() || $ids->count() > self::BULK_LIMIT) {
            throw ValidationException::withMessages(['ids' => 'Pilih 1 sampai '.self::BULK_LIMIT.' pesanan.']);
        }

        $orders = Order::with('items')->whereIn('public_ref', $ids)->whereIn('status', [Order::PAID, Order::PROCESSING])->orderBy('paid_at')->orderBy('id')->get();

        $lines = $orders->flatMap(fn (Order $order) => $order->items)
            ->groupBy('sku_snapshot')
            ->map(fn ($items, $sku) => [
                'sku' => $sku,
                'product_name' => $items->first()->product_name_snapshot,
                'variant_name' => $items->first()->variant_name_snapshot,
                'quantity' => (int) $items->sum('quantity'),
                'orders' => $items->pluck('order_id')->unique()->count(),
            ])
            ->sortBy([['product_name', 'asc'], ['sku', 'asc']])
            ->values();

        return $this->success('Pick list retrieved.', [
            'generated_at' => now()->toIso8601String(),
            'requested' => $ids->count(),
            'skipped' => $ids->count() - $orders->count(),
            'total_quantity' => (int) $lines->sum('quantity'),
            'lines' => $lines,
            'orders' => $orders->map(fn (Order $order) => [
                'order_number' => $order->order_number,
                'courier' => strtoupper(trim($order->shipping_courier.' '.$order->shipping_service)),
                'paid_at' => $order->paid_at,
                'items' => $order->items->map(fn (OrderItem $item) => [
                    'sku' => $item->sku_snapshot,
                    'name' => $item->product_name_snapshot,
                    'variant' => $item->variant_name_snapshot,
                    'quantity' => $item->quantity,
                ]),
            ])->values(),
        ]);
    }

    public function shipments(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();
        $shipping = $request->string('shipping_status')->trim()->toString();

        $page = Order::with('shipment')
            ->whereIn('status', [Order::PROCESSING, Order::SHIPPED, Order::COMPLETED])
            ->when($shipping !== '', fn ($query) => $query->where('shipping_status', $shipping))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('order_number', 'like', "%{$search}%")
                ->orWhere('customer_name', 'like', "%{$search}%")))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->paged('Shipments retrieved.', $page, fn (Order $order) => [
            'id' => $order->public_ref,
            ...$order->only(['order_number', 'status', 'shipping_status', 'shipping_courier', 'shipping_service']),
            'recipient' => $order->shipping_address['recipient'] ?? null,
            'city' => $order->shipping_address['city'] ?? null,
            'waybill_id' => $order->shipment?->waybill_id,
            // OrderActions butuh `shipment` untuk tahu resi sudah dibuat; tanpanya tombol Proses Pesanan muncul lagi.
            'shipment' => $order->shipment?->only(['provider', 'status', 'waybill_id', 'note']),
            'shipped_at' => $order->shipment?->shipped_at,
            'delivered_at' => $order->shipment?->delivered_at,
        ]);
    }

    /**
     * Status pembayaran hanya untuk dilihat (D-041). Tidak ada jalur ubah manual.
     */
    public function payments(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();
        $payment = $request->string('payment_status')->trim()->toString();

        $page = Order::query()
            ->when($payment !== '', fn ($query) => $query->where('payment_status', $payment))
            ->when($search !== '', fn ($query) => $query->where('order_number', 'like', "%{$search}%"))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        // Dana masuk untuk pesanan yang sudah ditutup: ditandai supaya Admin Toko melihat tombol "dana sudah dikembalikan".
        $needsRefund = Order::latePaymentClosed()->whereIn('id', collect($page->items())->pluck('id'))->pluck('id')->all();

        return $this->paged('Payments retrieved.', $page, fn (Order $order) => ['id' => $order->public_ref] + $order->only([
            'order_number', 'payment_status', 'total', 'paid_at', 'expires_at', 'created_at',
        ]) + ['needs_refund' => in_array($order->id, $needsRefund, true)]);
    }

    /** Dana masuk untuk pesanan yang sudah ditutup sudah dikembalikan manual. Satu Admin Toko cukup; catatan wajib. */
    public function markLateRefunded(Request $request, Order $order, CancellationService $cancellations): JsonResponse
    {
        $validated = $request->validate(
            ['note' => ['required', 'string', 'max:500']],
            ['note.required' => 'Catatan wajib diisi, misalnya referensi transfer.', 'note.max' => 'Catatan maksimal 500 karakter.'],
        );

        $note = trim(strip_tags($validated['note']));
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'Catatan wajib diisi, misalnya referensi transfer.']);
        }

        $cancellations->markLatePaymentRefunded($order, $note, $request->user());

        return $this->success('Late payment refund recorded.');
    }

    /** Terima massal (D-228): Dibayar ke Diproses, sama dengan tombol Mulai proses per pesanan. */
    public function bulkProcess(Request $request, OrderStatusService $status): JsonResponse
    {
        return $this->bulk($request, self::BULK_LIMIT, 'order.bulk_processed', fn (Order $order) => $status->startProcessing($order, $request->user()));
    }

    /** Proses massal (D-228): resi Biteship sungguhan, sama dengan Proses Pesanan per pesanan dengan pilihan Biteship. */
    public function bulkArrange(Request $request, OrderStatusService $status): JsonResponse
    {
        return $this->bulk($request, self::BULK_ARRANGE_LIMIT, 'order.bulk_arranged', fn (Order $order) => $status->arrange($order, $request->user(), 'biteship'));
    }

    /**
     * Tiap pesanan lewat OrderStatusService dalam transaksi dan kunci barisnya sendiri, jadi aturan transisi, hold, stok, dan notifikasi sama
     * dengan aksi satuan. Satu pesanan gagal tidak menghentikan yang lain. Pesanan yang sudah berubah (permintaan ganda) dilewati dengan alasan.
     * Setiap pesanan dicatat di audit log dengan nomor batch supaya satu aksi massal bisa ditelusuri.
     */
    private function bulk(Request $request, int $limit, string $action, callable $run): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.$limit],
            'ids.*' => ['required', 'uuid', 'distinct'],
            'batch' => ['nullable', 'uuid'],
        ], ['ids.required' => "Pilih 1 sampai {$limit} pesanan.", 'ids.min' => "Pilih 1 sampai {$limit} pesanan.", 'ids.max' => "Pilih 1 sampai {$limit} pesanan."]);

        $batch = $validated['batch'] ?? (string) Str::uuid();
        $orders = Order::whereIn('public_ref', $validated['ids'])->get()->keyBy('public_ref');
        $results = [];

        foreach ($validated['ids'] as $id) {
            $order = $orders->get($id);

            if (! $order) {
                $results[] = ['id' => $id, 'order_number' => null, 'result' => 'skipped', 'reason' => 'Pesanan tidak ditemukan.'];

                continue;
            }

            try {
                $run($order);
                $outcome = ['result' => 'done', 'reason' => null];
            } catch (ValidationException $e) {
                $outcome = ['result' => 'skipped', 'reason' => collect($e->errors())->flatten()->first()];
            } catch (Throwable $e) {
                report($e);
                $outcome = ['result' => 'failed', 'reason' => 'Terjadi galat. Coba lagi, atau proses pesanan ini satu per satu.'];
            }

            AuditLog::record($action, $order, ['batch' => $batch, ...$outcome], $request->user()->id);
            $results[] = ['id' => $id, 'order_number' => $order->order_number, ...$outcome];
        }

        return $this->success('Bulk action finished.', ['batch' => $batch, 'results' => $results]);
    }

    public function startProcessing(Request $request, Order $order, OrderStatusService $status): JsonResponse
    {
        $status->startProcessing($order, $request->user());

        return $this->success('Order updated.');
    }

    public function ship(Request $request, Order $order, OrderStatusService $status): JsonResponse
    {
        $validated = $request->validate(
            ['waybill_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/']],
            ['waybill_id.regex' => 'Nomor resi hanya boleh huruf, angka, dan tanda hubung.', 'waybill_id.max' => 'Nomor resi terlalu panjang.'],
        );

        // Resi kosong = buat pengiriman di Biteship (resi otomatis, D-082). Resi diisi = cadangan manual atau koreksi.
        filled($validated['waybill_id'] ?? null)
            ? $status->ship($order, $validated['waybill_id'], $request->user())
            : $status->shipViaBiteship($order, $request->user());

        return $this->success('Order updated.');
    }

    /** "Proses Pesanan": resi Biteship (default) atau resi manual dengan catatan. */
    public function arrange(Request $request, Order $order, OrderStatusService $status): JsonResponse
    {
        $validated = $request->validate([
            'method' => ['required', 'in:biteship,manual'],
            'waybill_id' => ['required_if:method,manual', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['waybill_id.required_if' => 'Nomor resi wajib diisi untuk resi manual.', 'waybill_id.regex' => 'Nomor resi hanya boleh huruf, angka, dan tanda hubung.', 'waybill_id.max' => 'Nomor resi terlalu panjang.', 'note.max' => 'Catatan maksimal 300 karakter.']);

        $status->arrange($order, $request->user(), $validated['method'], $validated['waybill_id'] ?? null, isset($validated['note']) ? trim(strip_tags($validated['note'])) ?: null : null);

        return $this->success('Order processed.');
    }

    public function markShipped(Request $request, Order $order, OrderStatusService $status): JsonResponse
    {
        $status->markShipped($order, $request->user());

        return $this->success('Order updated.');
    }

    /** Satu foto bukti terima kurir (D-234). Hanya pemegang orders.view; index di luar daftar = 404. */
    public function deliveryProof(Order $order, int $index): Response
    {
        $path = ((array) $order->shipment?->delivery_proofs)[$index] ?? null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, "bukti-terima-{$order->order_number}-".($index + 1).'.webp', ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Data label pengiriman. Tanpa harga, pembayaran, dan email (D-041): label dibaca staf gudang dan kurir.
     * Nama dan telepon penerima sengaja utuh (kurir dan gudang butuh data lengkap) dan hanya keluar dari endpoint ini.
     * Kode sortir kurir (`routing_code`) hanya ada bila Biteship mengisinya saat order dibuat; resi manual tidak punya.
     */
    public function label(Order $order): JsonResponse
    {
        $order->load(['items', 'shipment']);

        if (! $order->shipment?->waybill_id) {
            return $this->error('Belum ada nomor resi untuk dicetak.', ['status' => ['Belum ada nomor resi untuk dicetak.']], 422);
        }

        $warehouse = Warehouse::find($order->warehouse_id);
        $address = $order->shipping_address;

        return $this->success('Label retrieved.', [
            'order_number' => $order->order_number,
            'provider' => $order->shipment->provider,
            'waybill_id' => $order->shipment->waybill_id,
            'note' => $order->shipment->note,
            'courier' => strtoupper($order->shipping_courier.' '.$order->shipping_service),
            // Nama kurir besar di kepala label supaya staf mudah memilah paket; kode tak dikenal tampil apa adanya.
            'courier_name' => mb_strtoupper(CustomerNotifier::courier($order)),
            'service_code' => strtoupper((string) $order->shipping_service),
            'routing_code' => $order->shipment->routing_code,
            'ship_date' => ($order->shipment->shipped_at ?? $order->shipment->created_at)?->format('Y-m-d'),
            'sender' => ['name' => 'Tuffero Bakery', 'city' => $warehouse?->city, 'address' => $warehouse?->address, 'postal_code' => $warehouse?->postal_code, 'phone' => $warehouse?->phone],
            'recipient' => [
                'name' => $address['recipient'] ?? $order->customer_name,
                'phone' => $address['phone'] ?? $order->customer_phone,
                'address' => Order::addressLine($address).' '.($address['postal_code'] ?? ''),
            ],
            'weight_gram' => (int) $order->items->sum(fn (OrderItem $item) => $item->weight_gram_snapshot * $item->quantity),
            'website' => self::WEBSITE,
            'qr' => WaybillQr::rows($order->shipment->waybill_id),
            'qty_total' => (int) $order->items->sum('quantity'),
            'items' => $order->items->map(fn (OrderItem $item) => ['name' => $item->product_name_snapshot, 'variant' => $item->variant_name_snapshot, 'sku' => $item->sku_snapshot, 'quantity' => $item->quantity]),
        ]);
    }

    public function complete(Request $request, Order $order, OrderStatusService $status): JsonResponse
    {
        $status->complete($order, $request->user());

        return $this->success('Order updated.');
    }

    /** @return array<string, mixed> */
    private function presentItem(OrderItem $item): array
    {
        return [
            'sku' => $item->sku_snapshot,
            'product_name' => $item->product_name_snapshot,
            'variant_name' => $item->variant_name_snapshot,
            'unit_price' => $item->unit_price,
            'quantity' => $item->quantity,
            'line_total' => $item->line_total,
        ];
    }

    /** @param LengthAwarePaginator<int, Order> $page */
    private function paged(string $message, LengthAwarePaginator $page, callable $present): JsonResponse
    {
        return $this->success($message, [
            'items' => collect($page->items())->map($present)->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}
