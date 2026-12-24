<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Refund;
use App\Models\RefundReturn;
use App\Services\PaymentRefundService;
use App\Services\RefundReturnService;
use App\Services\RefundService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Halaman Refund admin. Izin: refunds.view melihat, refunds.process (CS) menghubungi pelanggan, memeriksa video, dan mencatat transfer,
 * refunds.decide (Admin Toko, D-239) menyetujui atau menolak dan menerbitkan resi retur, refunds.receive (Gudang dan Admin Toko)
 * memeriksa barang retur yang tiba.
 */
class RefundController extends Controller
{
    /** Cara kirim resi retur (D-277), dipilih pemegang `refunds.decide`: Admin Toko dan Super Admin. */
    private const COLLECTION_RULE = ['sometimes', 'in:'.RefundReturn::PICKUP.','.RefundReturn::DROP_OFF];

    use ApiResponse;

    public function __construct(private RefundService $refunds, private RefundReturnService $returns, private PaymentRefundService $payments) {}

    public function index(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();
        $status = $request->string('status')->trim()->toString();
        // D-249: menu Refund (dana kembali) dan Retur & Tukar (kirim ulang, tukar, voucher) memakai daftar yang sama.
        $kind = $request->string('kind')->toString();
        $byKind = fn ($query) => $query->when($kind === 'refund', fn ($q) => $q->where('customer_choice', 'refund'))
            ->when($kind === 'replacement', fn ($q) => $q->whereIn('customer_choice', Refund::REPLACEMENT_CHOICES));

        $page = Refund::with('order:id,order_number,customer_name', 'returnShipment')
            ->tap($byKind)
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('refund_number', 'like', "%{$search}%")
                ->orWhereHas('order', fn ($order) => $order
                    ->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%"))))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->success('Refunds retrieved.', [
            'items' => collect($page->items())->map(fn (Refund $refund) => $this->row($refund))->values(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                // Jumlah per status untuk penyaring cepat; tidak ikut pencarian supaya angkanya tetap.
                'counts' => Refund::query()->tap($byKind)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status'),
            ],
        ]);
    }

    public function show(Refund $refund): JsonResponse
    {
        $refund->load('order.shipment', 'items.orderItem', 'histories.actor:id,name', 'decidedBy:id,name', 'returnShipment');

        return $this->success('Refund retrieved.', $this->row($refund) + [
            'description' => $refund->description,
            'return' => ($return = $refund->returnShipment) ? [
                ...$return->only(['courier_label', 'collection_method', 'fee', 'payer', 'status', 'waybill_id', 'issued_at', 'expires_at', 'send_by', 'received_at', 'received_condition', 'received_note']),
                'can_issue' => $refund->status === Refund::APPROVED && $refund->goods_waived_at === null && $return->received_at === null && in_array($return->status, RefundReturn::ISSUABLE, true),
            ] : null,
            'contact_preference' => $refund->contact_preference,
            'requester_email' => $refund->requester_email,
            'requester_phone' => $refund->requester_phone,
            'evidence_status' => $refund->evidence_status,
            'evidence_channel' => $refund->evidence_channel,
            'evidence_received_at' => $refund->evidence_received_at,
            'evidence_note' => $refund->evidence_note,
            'evidence_files' => collect($refund->evidence_files ?? [])->map(fn (array $file, int $i) => ['url' => "/api/v1/admin/refunds/{$refund->public_ref}/evidence/{$i}", 'video' => str_starts_with($file['mime'], 'video/')])->all(),
            'rejection_reason' => $refund->rejection_reason,
            'admin_note' => $refund->admin_note,
            'refund_reference' => $refund->refund_reference,
            'refunded_at' => $refund->refunded_at,
            // Refund lewat Midtrans (D-246): tombol tampil bila berlaku; hasil percobaan terakhir untuk CS.
            'auto_refund_available' => $this->payments->availableForRefund($refund),
            'auto_refund_status' => $refund->auto_refund_status,
            'auto_refund_error' => $refund->auto_refund_error,
            'decided_at' => $refund->decided_at,
            'decided_by' => $refund->decidedBy?->name,
            'terms_version' => $refund->terms_version,
            'received_at' => $this->refunds->receivedAt($refund->order)?->toIso8601String(),
            // Ongkir yang dibayar pelanggan (tarif penuh dikurangi potongan gratis ongkir, D-126).
            'order_shipping_fee' => (int) $refund->order->shipping_fee - (int) $refund->order->shipping_discount,
            // Bagian ongkir awal bila seluruh nilai yang diminta disetujui (D-270); dihitung ulang server saat menyetujui.
            'shipping_estimate' => $refund->isOpen() ? $this->refunds->shippingShare($refund, $refund->requested_amount) : $refund->shipping_amount,
            // Pengecualian kirim balik (D-270).
            'can_waive_goods' => $refund->canWaiveGoods(),
            'goods_waived_at' => $refund->goods_waived_at,
            'goods_waived_note' => $refund->goods_waived_note,
            'payment_status' => $refund->order->payment_status,
            'items' => $refund->items->map(fn ($line) => [
                'name' => $line->orderItem->product_name_snapshot,
                'variant' => $line->orderItem->variant_name_snapshot,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price_snapshot,
                'line_amount' => $line->line_amount,
            ])->values(),
            'history' => $refund->histories->map(fn ($entry) => [
                'from' => $entry->from_status, 'to' => $entry->to_status, 'source' => $entry->source,
                'by' => $entry->actor?->name, 'reason' => $entry->reason, 'at' => $entry->created_at,
            ])->values(),
        ]);
    }

    public function contacted(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:300']], ['note.max' => 'Catatan maksimal 300 karakter.']);

        $this->refunds->contacted($refund, $this->clean($validated['note'] ?? null), $request->user());

        return $this->success('Refund updated.');
    }

    /** Satu foto atau video bukti dari pelanggan (D-244). Mendukung Range supaya video bisa diputar dan digeser di Safari. */
    public function evidenceFile(Refund $refund, int $index): BinaryFileResponse
    {
        $file = ($refund->evidence_files ?? [])[$index] ?? null;
        abort_unless($file && Storage::disk('local')->exists($file['path']), 404);

        return response()->file(Storage::disk('local')->path($file['path']), ['Content-Type' => $file['mime'], 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function evidence(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate([
            'result' => ['required', 'in:received,insufficient'],
            'channel' => ['required', 'in:whatsapp,email,website'],
            'note' => ['required', 'string', 'max:200'],
        ], ['note.required' => 'Catatan pemeriksaan video wajib diisi.', 'note.max' => 'Catatan maksimal 200 karakter.']);

        $this->refunds->recordEvidence($refund, $validated['result'], $validated['channel'], $this->clean($validated['note']) ?? '', $request->user());

        return $this->success('Refund updated.');
    }

    public function approve(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate([
            'approved_amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:300'],
            'collection_method' => self::COLLECTION_RULE,
        ], ['approved_amount.required' => 'Nilai yang disetujui wajib diisi.', 'approved_amount.min' => 'Nilai disetujui minimal Rp1.', 'note.max' => 'Catatan maksimal 300 karakter.']);

        $approved = $this->refunds->approve($refund, (int) $validated['approved_amount'], $this->clean($validated['note'] ?? null), $request->user());

        // Persetujuan sudah tersimpan; Biteship yang gagal tidak membatalkannya. Resi bisa dibuat lagi dari rincian refund.
        $problem = null;
        if ($approved->needsGoodsBack() && in_array($approved->returnShipment?->status, RefundReturn::ISSUABLE, true)) {
            try {
                $this->returns->issue($approved, $request->user(), $validated['collection_method'] ?? RefundReturn::PICKUP);
            } catch (ValidationException $e) {
                $problem = collect($e->errors())->flatten()->first();
            }
        }

        return $this->success('Refund approved.', ['label_problem' => $problem]);
    }

    /** Pengecualian kirim balik per pengajuan oleh Admin Toko, dengan alasan (D-270). */
    public function waiveGoods(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:200']], ['note.required' => 'Alasan pengecualian wajib diisi.', 'note.max' => 'Alasan maksimal 200 karakter.']);
        $note = $this->clean($validated['note']) ?? throw ValidationException::withMessages(['note' => 'Alasan pengecualian wajib diisi.']);

        $this->refunds->waiveGoods($refund, $note, $request->user());

        return $this->success('Return waived.');
    }

    public function returnLabel(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate(['collection_method' => self::COLLECTION_RULE]);
        $this->returns->issue($refund, $request->user(), $validated['collection_method'] ?? RefundReturn::PICKUP);

        return $this->success('Return label created.');
    }

    /** Daftar barang retur untuk pemeriksa (Gudang): tanpa nominal, kontak, dan alamat pelanggan (D-041). */
    public function returns(Request $request): JsonResponse
    {
        $done = $request->boolean('done');
        $search = $request->string('search')->trim()->toString();

        $page = RefundReturn::with('refund.order:id,order_number,customer_name', 'refund.items.orderItem')
            ->when($done, fn ($query) => $query->whereNotNull('received_at'), fn ($query) => $query->whereNull('received_at')->whereHas('refund', fn ($refund) => $refund->where('status', Refund::APPROVED)->whereNull('goods_waived_at')))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('waybill_id', 'like', "%{$search}%")
                ->orWhereHas('refund', fn ($refund) => $refund->where('refund_number', 'like', "%{$search}%")
                    ->orWhereHas('order', fn ($order) => $order->where('order_number', 'like', "%{$search}%")))))
            ->orderByRaw("status = 'delivered' DESC")->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->success('Returns retrieved.', [
            'items' => collect($page->items())->map(fn (RefundReturn $return) => [
                'id' => $return->refund->public_ref,
                'refund_number' => $return->refund->refund_number,
                'order_number' => $return->refund->order->order_number,
                'customer_name' => $return->refund->order->customer_name,
                'reason_type' => $return->refund->reason_type,
                ...$return->only(['courier_label', 'collection_method', 'waybill_id', 'status', 'received_at', 'received_condition', 'received_note']),
                'items' => $return->refund->items->map(fn ($line) => ['name' => $line->orderItem->product_name_snapshot, 'variant' => $line->orderItem->variant_name_snapshot, 'quantity' => $line->quantity])->values(),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Rincian satu barang retur untuk pemeriksa (Gudang dan Admin Toko): barang, kurir, status paket, dan bukti pelanggan. */
    public function returnShow(Request $request, Refund $refund): JsonResponse
    {
        $refund->load('order:id,order_number,customer_name', 'items.orderItem', 'returnShipment.receivedBy:id,name');
        $return = $refund->returnShipment;
        abort_if($return === null, 404);

        return $this->success('Return retrieved.', [
            'id' => $refund->public_ref,
            'refund_number' => $refund->refund_number,
            'order_number' => $refund->order->order_number,
            'customer_name' => $refund->order->customer_name,
            'reason_type' => $refund->reason_type,
            'refund_status' => $refund->status,
            'created_at' => $refund->created_at,
            ...$return->only(['courier_label', 'collection_method', 'payer', 'status', 'waybill_id', 'issued_at', 'expires_at', 'received_at', 'received_condition', 'received_note']),
            'received_by' => $return->receivedBy?->name,
            // Sama seperti RefundDetail: pemeriksa pertama, atau Admin Toko yang memutuskan ulang barang bermasalah.
            'can_check' => $refund->status === Refund::APPROVED && $refund->goods_waived_at === null && ($return->received_at === null || ($return->received_condition === 'problem' && $request->user()->can('refunds.decide'))),
            'can_view_refund' => $request->user()->can('refunds.view'),
            'items' => $refund->items->map(fn ($line) => ['name' => $line->orderItem->product_name_snapshot, 'variant' => $line->orderItem->variant_name_snapshot, 'quantity' => $line->quantity])->values(),
            'evidence_files' => collect($refund->evidence_files ?? [])->map(fn (array $file, int $i) => ['url' => "/api/v1/admin/refund-returns/{$refund->public_ref}/evidence/{$i}", 'video' => str_starts_with($file['mime'], 'video/')])->all(),
        ]);
    }

    public function received(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate([
            'condition' => ['required', 'in:good,problem'],
            'note' => ['nullable', 'required_if:condition,problem', 'string', 'max:200'],
        ], ['condition.required' => 'Pilih hasil pemeriksaan.', 'note.required_if' => 'Tulis masalah barangnya.', 'note.max' => 'Catatan maksimal 200 karakter.']);

        $this->returns->receive($refund, $validated['condition'], $this->clean($validated['note'] ?? null), $request->user());

        return $this->success('Return checked.');
    }

    public function reject(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']], ['reason.required' => 'Alasan penolakan wajib diisi.', 'reason.max' => 'Alasan maksimal 255 karakter.']);

        $this->refunds->reject($refund, $this->clean($validated['reason']) ?? '', $request->user());

        return $this->success('Refund rejected.');
    }

    public function choice(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate(
            ['choice' => ['required', 'in:refund,resend,voucher'], 'note' => ['nullable', 'string', 'max:300']],
            ['choice.required' => 'Pilihan pelanggan wajib diisi.', 'choice.in' => 'Pilihan tidak dikenal.', 'note.max' => 'Catatan maksimal 300 karakter.'],
        );

        $this->refunds->choose($refund, $validated['choice'], $this->clean($validated['note'] ?? null), $request->user());

        return $this->success('Refund updated.');
    }

    public function cancel(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:300']], ['note.required' => 'Alasan pembatalan wajib diisi.', 'note.max' => 'Catatan maksimal 300 karakter.']);

        $this->refunds->cancel($refund, $this->clean($validated['note']) ?? '', $request->user());

        return $this->success('Refund cancelled.');
    }

    public function refunded(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['reference.required' => 'Referensi transfer wajib diisi (bukan nomor rekening).', 'reference.max' => 'Referensi maksimal 100 karakter.', 'note.max' => 'Catatan maksimal 300 karakter.']);

        $this->refunds->markRefunded($refund, $this->clean($validated['reference']) ?? '', $this->clean($validated['note'] ?? null), $request->user());

        return $this->success('Refund completed.');
    }

    /** Dana dikembalikan lewat Refund API Midtrans (D-246). Gagal = pesan ke CS untuk transfer manual. */
    public function autoRefund(Request $request, Refund $refund): JsonResponse
    {
        $result = $this->payments->attemptRefund($refund, $request->user());

        return match ($result) {
            'done' => $this->success('Refund completed via Midtrans.'),
            'failed' => $this->error('Midtrans menolak refund. Transfer manual atau coba lagi.', ['refund' => [$refund->fresh()->auto_refund_error ?? 'Midtrans menolak refund.']], 422),
            default => $this->error('Refund lewat Midtrans tidak berlaku untuk pengajuan ini.', [], 422),
        };
    }

    /** @return array<string, mixed> */
    private function row(Refund $refund): array
    {
        return [
            'id' => $refund->public_ref,
            'refund_number' => $refund->refund_number,
            'order_number' => $refund->order->order_number,
            'customer_name' => $refund->order->customer_name,
            'reason_type' => $refund->reason_type,
            'status' => $refund->status,
            'requested_amount' => $refund->requested_amount,
            'approved_amount' => $refund->approved_amount,
            'shipping_amount' => $refund->shipping_amount,
            'customer_choice' => $refund->customer_choice,
            'refund_method' => $refund->refund_method,
            'return_fee' => $refund->return_fee,
            // Null = tanpa pengiriman balik; true = menunggu barang diterima dan dinyatakan sesuai (D-239).
            'awaiting_goods' => $refund->needsGoodsBack() ? $refund->goodsBackProblem() !== null : null,
            'total_refund' => $refund->totalRefund(),
            'due_at' => $refund->due_at,
            'is_overdue' => $refund->isOverdue(),
            'created_at' => $refund->created_at,
        ];
    }

    private function clean(?string $text): ?string
    {
        $text = $text === null ? null : trim(strip_tags($text));

        return $text === '' ? null : $text;
    }
}
