<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\RefundReturn;
use App\Models\Setting;
use App\Models\Warehouse;
use App\Services\CancellationService;
use App\Services\ConnectionChannels;
use App\Services\DokuService;
use App\Services\MidtransService;
use App\Services\PaymentGateways;
use App\Services\PaymentRefundService;
use App\Services\ProductReviewService;
use App\Services\RefundService;
use App\Services\Shipping\BiteshipTracker;
use App\Support\WaybillQr;
use App\Traits\ApiResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akses pesanan tamu (D-050, AUTH-14). Semua kegagalan memberi jawaban sama supaya keberadaan pesanan tidak bocor.
 */
class OrderController extends Controller
{
    use ApiResponse;

    public function show(Request $request, string $ref, CancellationService $cancellations, RefundService $refunds, PaymentRefundService $payments): JsonResponse
    {
        $order = Order::with('items.variant.product.images', 'items.review.photos', 'shipment', 'histories')->where('public_ref', $ref)->first();

        if (! $order || ! $this->canView($request, $order)) {
            return $this->error('Order not found.', [], 404);
        }

        $cancellation = $order->cancellationRequests()->latest('id')->first();
        // Belum dibayar: batal langsung tanpa persetujuan (D-138). Bila tidak tersedia (mati atau batas tercapai), jalur pengajuan ke CS tetap.
        $cancelNow = $cancellations->canCancelUnpaid($order);

        $data = [
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'payment_gateway_name' => PaymentGateways::NAMES[PaymentGateways::for($order)],
            'shipping_status' => $order->shipping_status,
            // Pesanan tamu (tanpa akun): halaman bayar meminta pembeli menyimpan tautan bertoken.
            'is_guest' => $order->user_id === null,
            'customer_name' => $order->customer_name,
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'shipping_address' => $order->shipping_address,
            'shipping_courier' => $order->shipping_courier,
            'shipping_service' => $order->shipping_service,
            'subtotal' => $order->subtotal,
            'discount_total' => $order->discount_total,
            'voucher_code' => $order->voucher_code,
            'voucher_label' => implode(' + ', array_filter([$order->voucher_code, $order->voucher_code_2])),
            'shipping_fee' => $order->shipping_fee,
            'shipping_discount' => $order->shipping_discount,
            'shipping_voucher_code' => $order->shipping_voucher_code,
            'total' => $order->total,
            'expires_at' => $order->expires_at,
            'created_at' => $order->created_at,
            // Pelacakan paket (kartu Lacak Paket): nomor resi diisi admin saat paket diserahkan ke kurir; waktu tiap tahap dari riwayat status pesanan kita.
            'shipment' => $order->shipment?->only(['waybill_id', 'status', 'shipped_at', 'delivered_at', 'updated_at']),
            'driver' => $order->shipment?->visibleDriver(),
            // Jumlah foto bukti terima kurir (D-236); berkasnya lewat deliveryProof() dengan akses yang sama.
            'delivery_proof_count' => count((array) $order->shipment?->delivery_proofs),
            'timeline' => $order->histories
                ->where('status_type', 'order')
                ->whereIn('to_status', [Order::PAID, Order::PROCESSING, Order::SHIPPED, Order::COMPLETED])
                ->sortBy('id')
                ->unique('to_status')
                ->mapWithKeys(fn ($history) => [$history->to_status => $history->created_at]),
            // Tombol Retur / Refund (D-250, D-282): open, waiting, opened, claimed, closed, atau null; sama dengan Pesanan Saya.
            'refund_state' => $refunds->requestState($order),
            // Semua pengajuan refund (D-245). Pengiriman balik barang (D-239) hanya ada bila dikirim dengan resi Tuffero: statusnya, dan resi yang bisa diunduh setelah ACC Admin Toko.
            'returns' => $order->refunds()->with(['returnShipment', 'items.orderItem'])->latest('id')->get()->map(fn (Refund $refund) => [
                'refund_number' => $refund->refund_number,
                'refund_status' => $refund->status,
                'refund_method' => $refund->refund_method,
                // Status awaiting_evidence juga dipakai saat CS baru menghubungi pelanggan, jadi kekurangannya disebut terpisah.
                'needs_evidence' => $refund->status === Refund::AWAITING_EVIDENCE && $refund->evidence_status === 'insufficient',
                'filed_at' => $refund->created_at,
                'items' => $refund->items->map(fn ($line) => trim($line->orderItem->product_name_snapshot.' '.$line->orderItem->variant_name_snapshot).' × '.$line->quantity),
                'has_shipment' => $refund->returnShipment !== null && $refund->goods_waived_at === null,
                ...($refund->returnShipment && $refund->goods_waived_at === null ? [
                    ...$refund->returnShipment->only(['courier_label', 'payer', 'fee', 'status', 'received_condition']),
                    'waybill_id' => $refund->returnShipment->activeWaybill(),
                    // Resi terbit saat diajukan, sebelum ada keputusan (D-294).
                    'early_label' => $refund->hasEarlyLabel(),
                    'label_ready' => $refund->sendingBack() && $refund->returnShipment->labelReady(),
                    'expires_at' => in_array($refund->returnShipment->status, RefundReturn::WAITING_PICKUP, true) ? $refund->returnShipment->expires_at : null,
                    'send_by' => $refund->sendingBack() && $refund->returnShipment->received_at === null ? $refund->returnShipment->send_by : null,
                ] : []),
                'customer_choice' => $refund->customer_choice,
                'needs_goods_back' => $refund->needsGoodsBack(),
                'decided_at' => $refund->decided_at,
                'goods_received_at' => $refund->returnShipment?->isGood() ? $refund->returnShipment->received_at : null,
                'completed_at' => $refund->refunded_at,
                'lines' => $refund->items->map(fn ($line) => [
                    ...$line->orderItem->only(['product_name_snapshot', 'variant_name_snapshot']),
                    'quantity' => $line->quantity,
                    'photo' => ($path = $order->items->firstWhere('id', $line->order_item_id)?->variant?->product?->images->first()?->path) ? '/storage/'.$path : null,
                ]),
                // Isi pengajuan pelanggan sendiri; alasan penolakan dan catatan staf tidak ikut (D-245).
                'detail' => [
                    ...$refund->only(['reason_type', 'description']),
                    // Ke mana dan kapan dana kembali (D-290); tanpa nomor transaksi atau pesan galat Midtrans.
                    'payout' => $payments->customerPayout($refund, $order),
                    // Tautan bertanda tangan 2 jam: <img> dan <video> tidak bisa membawa token pesanan tamu.
                    'evidence' => collect($refund->evidence_files ?? [])->values()->map(fn (array $file, int $i) => [
                        'url' => URL::temporarySignedRoute('refund.evidence', now()->addHours(2), ['refund' => $refund->public_ref, 'index' => $i], false),
                        'video' => str_starts_with($file['mime'], 'video/'),
                    ]),
                    'amounts' => $refund->customer_choice !== 'refund' ? null : (in_array($refund->status, [Refund::APPROVED, Refund::REFUNDED], true)
                        ? ['approved' => true, 'goods' => $refund->approved_amount, 'shipping' => $refund->shipping_amount, 'return_fee' => $refund->return_fee, 'total' => $refund->totalRefund()]
                        // Masih diproses: perkiraan dengan rumus persetujuan, sama dengan yang tampil di form. Ditutup: nilai barangnya saja.
                        : ['approved' => false, ...($refund->isOpen() ? $refunds->breakdown($refund->setRelation('order', $order), $refund->requested_amount) : ['goods' => $refund->requested_amount])]),
                ],
            ]),
            'can_cancel_now' => $cancelNow,
            // Pembatalan menunggu gateway (A1, 22 Des 2026): tombol bayar dan batal disembunyikan, sistem mencoba ulang tiap menit.
            'cancel_pending' => $order->cancel_requested_at !== null && $order->isUnpaid(),
            'can_change_method' => $order->canChangePaymentMethod(),
            // Form pengajuan hanya untuk pesanan dibayar yang belum dikirim; belum dibayar memakai tombol batal langsung.
            'can_cancel' => $order->canBeCancelled() && ! $order->isUnpaid() && ! $cancellation?->isOpen(),
            'cancellation' => $cancellation ? [
                ...$cancellation->only(['request_number', 'status', 'rejection_reason']),
                // Tombol hubungi CS di halaman pesanan selama pengajuan masih berjalan.
                'contact' => $cancellation->isOpen() ? $this->contact($order, $cancellation->request_number) : null,
                'payout' => $payments->customerPayout($cancellation, $order),
            ] : null,
            'items' => $order->items->map(fn (OrderItem $item) => [
                'sku' => $item->sku_snapshot,
                'product_name' => $item->product_name_snapshot,
                'variant_name' => $item->variant_name_snapshot,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'line_total' => $item->line_total,
                'photo' => ($path = $item->variant?->product?->images->first()?->path) ? '/storage/'.$path : null,
                'can_review' => $order->status === Order::COMPLETED && $item->variant?->product_id !== null && ($item->review === null || $item->review->is_auto),
                // Bintang otomatis yang belum dikonfirmasi (D-241): mengisi form, belum tayang.
                'auto_rating' => $item->review?->is_auto ? $item->review->rating : null,
                // Ulasan yang disembunyikan admin tidak tampil lagi, juga bagi penulisnya.
                'review' => $item->review?->is_published ? [...$item->review->only(['rating', 'body']), 'photos' => $item->review->photos->map->present()->values()] : null,
            ]),
        ];

        return $this->success('Order retrieved.', $this->canAccess($request, $order) ? $data : $this->withoutPersonalData($data));
    }

    /**
     * Ulasan produk dari pembeli: hanya setelah pesanan selesai, satu kali per barang pesanan. Nama ditampilkan disingkat.
     */
    public function review(Request $request, string $ref, ProductReviewService $reviews): JsonResponse
    {
        $order = Order::with('items.variant', 'items.review')->where('public_ref', $ref)->first();

        // review_access: dibuka tautan penilaian bertanda tangan (D-264), hanya berlaku untuk endpoint ini.
        if (! $order || (! $this->canAccess($request, $order) && $request->session()->get("review_access.{$ref}") !== true)) {
            return $this->error('Order not found.', [], 404);
        }

        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:64'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'body' => ['nullable', 'string', 'max:1000'],
            'photos' => ['sometimes', 'array', 'max:'.ProductReviewService::MAX_PHOTOS],
            'photos.*' => ProductReviewService::PHOTO_RULES,
        ]);

        $item = $order->items->firstWhere('sku_snapshot', $validated['sku']);
        $productId = $item?->variant?->product_id;

        if ($order->status !== Order::COMPLETED || ! $productId) {
            return $this->error('Order cannot be reviewed.', [], 422);
        }

        // Cek awal supaya foto ulasan ganda tidak diproses; kunci unik order_item_id tetap penjaga terakhir.
        if ($item->review !== null && ! $item->review->is_auto) {
            return $this->error('Item already reviewed.', [], 422);
        }

        try {
            $reviews->create($item, $productId, ProductReviewService::authorName($order->customer_name), (int) $validated['rating'], filled($validated['body'] ?? null) ? trim($validated['body']) : null, $request->file('photos', []));
        } catch (UniqueConstraintViolationException) {
            return $this->error('Item already reviewed.', [], 422);
        }

        return $this->success('Review saved.', [], 201);
    }

    /**
     * Periksa status bayar langsung ke gateway pesanan ini. Pesanan hanya berubah bila gateway sendiri menyatakan lunas (BR-11); respons hanya status terkini.
     */
    public function syncPayment(Request $request, string $ref): JsonResponse
    {
        $order = Order::where('public_ref', $ref)->first();

        if (! $order || ! $this->canAccess($request, $order)) {
            return $this->error('Order not found.', [], 404);
        }

        PaymentGateways::service(PaymentGateways::for($order))->syncStatus($order);

        return $this->success('Payment status checked.', ['status' => $order->fresh()->status]);
    }

    /**
     * Riwayat paket per hub/kota dari kurir lewat Biteship. Tidak tersedia (available: false) bukan galat: kartu pelacakan tetap tampil dari data pesanan.
     */
    public function tracking(Request $request, string $ref, BiteshipTracker $tracker): JsonResponse
    {
        $order = Order::with('shipment')->where('public_ref', $ref)->first();

        if (! $order || ! $this->canView($request, $order)) {
            return $this->error('Order not found.', [], 404);
        }

        $events = $order->shipment ? $tracker->sync($order->shipment) : null;

        return $this->success('Tracking retrieved.', ['available' => $events !== null, 'events' => $events ?? [], 'driver' => $this->canAccess($request, $order) ? $order->shipment?->visibleDriver() : null]);
    }

    /** Satu foto bukti terima kurir untuk pemilik pesanan (D-236): akses sama dengan halaman pesanan; index di luar daftar = 404. */
    public function deliveryProof(Request $request, string $ref, int $index): Response
    {
        $order = Order::with('shipment')->where('public_ref', $ref)->first();
        $path = $order && $this->canAccess($request, $order) ? (((array) $order->shipment?->delivery_proofs)[$index] ?? null) : null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, "bukti-terima-{$order->order_number}-".($index + 1).'.webp', ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Riwayat paket retur dari kurir. Tidak disimpan ke database: cache dan batas harian BiteshipTracker cukup. Kurir hanya untuk pemilik pesanan, selama menuju penjemputan (D-284). */
    public function returnTracking(Request $request, string $ref, string $number, BiteshipTracker $tracker): JsonResponse
    {
        $order = Order::where('public_ref', $ref)->first();
        $refund = $order && $this->canView($request, $order) ? $order->refunds()->where('refund_number', $number)->whereNull('goods_waived_at')->with('returnShipment')->first() : null;
        $waybill = $refund?->returnShipment?->activeWaybill();

        if (! $waybill) {
            return $this->error('Waybill not found.', [], 404);
        }

        $return = $refund->returnShipment;
        $events = $tracker->history((string) $return->courier_code, $waybill);
        $coming = $this->canAccess($request, $order) && in_array($return->status, RefundReturn::COURIER_COMING, true);

        return $this->success('Tracking retrieved.', ['available' => filled($events), 'events' => $events ?? [], 'driver' => $coming ? $tracker->driver((string) $return->courier_code, $waybill) : null]);
    }

    /** Data resi retur untuk pemilik pesanan (D-239): akses sama dengan halaman pesanan. Gambar labelnya dibuat di browser. */
    public function returnLabel(Request $request, string $ref, string $number): JsonResponse
    {
        $order = Order::where('public_ref', $ref)->first();
        $refund = $order && $this->canAccess($request, $order) ? $order->refunds()->where('refund_number', $number)->returning()->with('returnShipment', 'items.orderItem')->first() : null;
        $return = $refund?->returnShipment;

        if (! $return || ! $return->labelReady()) {
            return $this->error('Label not found.', [], 404);
        }

        $warehouse = Warehouse::findOrFail($order->warehouse_id);
        $address = $return->pickup_address;

        return $this->success('Return label retrieved.', [
            'refund_number' => $refund->refund_number,
            'order_number' => $order->order_number,
            'courier' => $return->courier_label,
            // Susunan sama dengan resi kirim Tuffero (OrderLabelSheets.vue): nama kurir, kode layanan, berat, tanggal, tabel barang.
            'courier_code' => $return->courier_code,
            'courier_name' => mb_strtoupper((string) (trans('customer_mail.couriers')[$return->courier_code] ?? $return->courier_code)),
            'service' => strtoupper($return->service_code),
            'routing_code' => $return->routing_code,
            'waybill_id' => $return->waybill_id,
            'qr' => WaybillQr::rows($return->waybill_id),
            'weight_gram' => $return->weight_gram,
            'ship_date' => ($return->issued_at ?? $return->created_at)?->format('Y-m-d'),
            'sender' => ['name' => $address['recipient'] ?? $order->customer_name, 'phone' => $address['phone'] ?? $order->customer_phone, 'place' => trim(implode(' ', array_filter([$address['province'] ?? null, $address['city'] ?? null, $address['postal_code'] ?? null])))],
            'recipient' => ['name' => 'Tuffero Bakery', 'phone' => $warehouse->phone, 'address' => trim($warehouse->address.' '.$warehouse->postal_code)],
            'items' => $refund->items->map(fn ($line) => ['name' => $line->orderItem->product_name_snapshot, 'variant' => $line->orderItem->variant_name_snapshot, 'sku' => $line->orderItem->sku_snapshot, 'quantity' => $line->quantity])->values(),
            'qty_total' => (int) $refund->items->sum('quantity'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function requestCancellation(Request $request, string $ref, CancellationService $cancellations): JsonResponse
    {
        $order = Order::where('public_ref', $ref)->first();

        if (! $order || ! $this->canAccess($request, $order)) {
            return $this->error('Order not found.', [], 404);
        }

        // Teks alasan selalu wajib, termasuk untuk pilihan "Lainnya".
        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:20'],
            'contact' => ['required', 'string', 'max:190'],
            'reason_code' => ['required', Rule::in(array_keys(OrderCancellationRequest::REASONS))],
            'reason' => ['required', 'string', 'max:500'],
        ], ['reason.required' => 'reason_required', 'reason.max' => 'reason_too_long', 'reason_code.required' => 'reason_code_required', 'reason_code.in' => 'reason_code_required']);

        // Nomor pesanan + kontak harus cocok dengan pesanan ini. Jawaban sama untuk nomor salah maupun kontak salah.
        if (Order::findForContact($validated['order_number'], $validated['contact'])?->id !== $order->id) {
            return $this->error('Order details do not match.', ['order' => ['contact_mismatch']], 422);
        }

        // Kanal balasan mengikuti jenis kontak yang sudah cocok di server, bukan pilihan browser.
        $channel = str_contains($validated['contact'], '@') ? 'email' : 'whatsapp';

        $cancellation = $cancellations->submit($order, [
            'reason' => trim($validated['reason']),
            'reason_code' => $validated['reason_code'],
            'channel' => $channel,
        ]);

        return $this->success('Cancellation requested.', [
            'request_number' => $cancellation->request_number,
            'channel' => $channel,
            'contact' => $this->contact($order, $cancellation->request_number),
        ], 201);
    }

    /** Pembatalan langsung pesanan yang belum dibayar (D-138). Pesanan dibayar tetap lewat requestCancellation. */
    public function cancelNow(Request $request, string $ref, CancellationService $cancellations): JsonResponse
    {
        $order = Order::where('public_ref', $ref)->first();

        if (! $order || ! $this->canAccess($request, $order)) {
            return $this->error('Order not found.', [], 404);
        }

        // Gateway belum bisa menutup pembayaran: diproses di belakang (202), halaman menampilkan "Pembatalan sedang diproses".
        if ($cancellations->cancelUnpaid($order)->status !== Order::CANCELLED) {
            return $this->success('Cancellation pending.', ['cancel_pending' => true], 202);
        }

        return $this->success('Order cancelled.');
    }

    /** Ganti metode bayar: transaksi Midtrans lama ditutup, lalu pelanggan menekan Bayar lagi untuk memilih metode lain. */
    public function resetPayment(Request $request, string $ref, MidtransService $midtrans): JsonResponse
    {
        $order = Order::where('public_ref', $ref)->first();

        if (! $order || ! $this->canAccess($request, $order)) {
            return $this->error('Order not found.', [], 404);
        }

        $midtrans->resetTransaction($order);

        return $this->success('Payment method reset.');
    }

    public function payment(Request $request, string $ref): JsonResponse
    {
        $order = Order::where('public_ref', $ref)->first();

        if (! $order || ! $this->canAccess($request, $order)) {
            return $this->error('Order not found.', [], 404);
        }

        $gateway = PaymentGateways::for($order);
        $service = PaymentGateways::service($gateway);

        if (! $service->enabled()) {
            return $this->error('Payment is not available.', [], 503);
        }

        try {
            $data = $service instanceof DokuService
                ? ['payment_url' => $service->paymentUrl($order)]
                : ['snap_token' => $service->snapToken($order)];
        } catch (RuntimeException) {
            return $this->error('Payment is not available.', [], 503);
        }

        return $this->success('Payment token created.', ['gateway' => $gateway, ...$data]);
    }

    /**
     * Isi awal pesan chat CS (D-283) dan tautan email admin: hanya nomor pesanan dan nomor pengajuan, tanpa data pribadi (D-043),
     * dalam bahasa pesanan. Email yang dimatikan di master koneksi (D-156) tidak ditawarkan.
     *
     * @return array{chat: string, email: string|null}
     */
    private function contact(Order $order, string $requestNumber): array
    {
        $locale = $order->locale === 'en' ? 'en' : 'id';
        $params = ['order' => $order->order_number, 'request' => $requestNumber];
        $message = __('store.cancelContact.message', $params, $locale);
        $email = ConnectionChannels::email() ? Setting::where('key', 'contact.admin_email')->value('value') : null;

        return [
            'chat' => $message,
            'email' => $email ? 'mailto:'.$email.'?subject='.rawurlencode(__('store.cancelContact.subject', $params, $locale)).'&body='.rawurlencode($message) : null,
        ];
    }

    /** Satu foto atau video bukti untuk pelanggan; hak aksesnya diperiksa di show(), yang menerbitkan tautan bertanda tangan ini. Range didukung supaya video bisa digeser. */
    public function returnEvidence(Refund $refund, int $index): BinaryFileResponse
    {
        $file = ($refund->evidence_files ?? [])[$index] ?? null;
        abort_unless($file && Storage::disk('local')->exists($file['path']), 404);

        return response()->file(Storage::disk('local')->path($file['path']), ['Content-Type' => $file['mime'], 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Menerima nomor pesanan (TF) atau nomor pengajuan (RF); kontaknya tetap harus cocok dengan pesanannya. */
    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:20'],
            'contact' => ['required', 'string', 'max:190'],
        ]);

        $number = strtoupper(trim($validated['order_number']));
        $byRefund = str_starts_with($number, 'RF');
        $order = Order::findForContact($byRefund ? (string) Refund::where('refund_number', $number)->first()?->order?->order_number : $number, $validated['contact']);

        if (! $order) {
            return $this->error('Order not found.', [], 404);
        }

        $request->session()->put("order_access.{$order->public_ref}", true);

        return $this->success('Order found.', ['public_ref' => $order->public_ref, 'section' => $byRefund ? 'retur' : null]);
    }

    /** Melihat status saja: pemegang akses penuh, atau pembuka tautan bertanda tangan dari pesan otomatis (D-272). */
    private function canView(Request $request, Order $order): bool
    {
        return $this->canAccess($request, $order) || $request->session()->get("order_view.{$order->public_ref}") === true;
    }

    /**
     * Tampilan dari tautan pesan (D-272): status, barang, dan resi tetap ada; data pribadi disamarkan dan semua tindakan dimatikan.
     * Endpoint tindakan tetap memakai canAccess, jadi ini bukan satu-satunya penjaga.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutPersonalData(array $data): array
    {
        $name = Str::before(trim((string) $data['customer_name']), ' ');
        $address = (array) $data['shipping_address'];

        return [
            ...$data,
            'limited' => true,
            'customer_name' => $name,
            'customer_email' => null,
            'customer_phone' => null,
            'shipping_address' => ['recipient' => $name, 'phone' => '***', 'street' => '***', 'district' => '***', 'city' => $address['city'] ?? '', 'province' => $address['province'] ?? '', 'postal_code' => ''],
            'driver' => null,
            'delivery_proof_count' => 0,
            'can_cancel_now' => false,
            'can_change_method' => false,
            'can_cancel' => false,
            'cancellation' => $data['cancellation'] ? [...$data['cancellation'], 'payout' => null] : null,
            'returns' => $data['returns']->map(fn (array $return) => [...$return, 'label_ready' => false, 'detail' => null]),
            'items' => $data['items']->map(fn (array $item) => [...$item, 'can_review' => false]),
        ];
    }

    private function canAccess(Request $request, Order $order): bool
    {
        $token = $request->header('X-Order-Token');

        return ($order->user_id !== null && $order->user_id === $request->user()?->id)
            || $request->session()->get("order_access.{$order->public_ref}") === true
            || (is_string($token) && hash_equals($order->access_token_hash, hash('sha256', $token)));
    }
}
