<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Refund;
use App\Models\RefundReturn;
use App\Services\PaymentRefundService;
use App\Services\RefundReturnService;
use App\Services\RefundService;
use App\Support\Impersonation;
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

        $page = Refund::with('order:id,order_number,customer_name,discount_total,shipping_fee,shipping_discount', 'returnShipment')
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
            'complaint_number' => $refund->complaint?->complaint_number,
            'return' => ($return = $refund->returnShipment) ? [
                ...$return->only(['courier_label', 'fee', 'payer', 'status', 'waybill_id', 'issued_at', 'expires_at', 'send_by', 'received_at', 'received_condition', 'received_note']),
                // Resi terbit saat diajukan, sebelum ada keputusan (D-294).
                'early' => $refund->hasEarlyLabel(),
                'can_issue' => $refund->sendingBack() && $return->received_at === null && in_array($return->status, RefundReturn::ISSUABLE, true),
            ] : null,
            // Alasan Admin Toko belum boleh menyetujui: barang dari resi otomatis belum diperiksa (D-294).
            'decision_problem' => $refund->decisionProblem(),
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
            // Keterangan dana kembali (D-290): metode, status proses, waktu, dan nomor untuk dashboard Midtrans.
            'payout' => $this->payments->payout($refund, $refund->order),
            'decided_at' => $refund->decided_at,
            'decided_by' => Impersonation::actorName($refund->decidedBy, $refund, ['refund.approved', 'refund.rejected']),
            'terms_version' => $refund->terms_version,
            'received_at' => $this->refunds->receivedAt($refund->order)?->toIso8601String(),
            // Ongkir yang dibayar pelanggan (tarif penuh dikurangi potongan gratis ongkir, D-126).
            'order_shipping_fee' => (int) $refund->order->shipping_fee - (int) $refund->order->shipping_discount,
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
                'by' => $entry->actorLabel(), 'reason' => $entry->reason, 'at' => $entry->created_at,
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

    /** Rincian dana untuk nilai yang sedang diketik Admin Toko. Hanya dibaca; persetujuan menghitungnya lagi. */
    public function amounts(Request $request, Refund $refund): JsonResponse
    {
        [$amount, $withShipping, $isTotal] = $this->amountInput($request);
        abort_unless($refund->isOpen(), 422);

        return $this->success('Refund amounts calculated.', $this->refunds->decision($refund, $amount, $withShipping, $isTotal));
    }

    /**
     * Dana kembali diisi sebagai total (`total_amount`, D-289); kirim ulang, tukar, dan voucher sebagai nilai barang (`approved_amount`).
     *
     * @return array{int, bool, bool}
     */
    private function amountInput(Request $request): array
    {
        $validated = $request->validate([
            'total_amount' => ['prohibits:approved_amount', 'integer', 'min:1'],
            'approved_amount' => ['required_without:total_amount', 'integer', 'min:1'],
            'include_shipping' => ['sometimes', 'boolean'],
        ], [
            'approved_amount.required_without' => 'Nilai yang disetujui wajib diisi.', 'approved_amount.min' => 'Nilai disetujui minimal Rp1.',
            'total_amount.integer' => 'Total dana harus berupa angka bulat.', 'total_amount.min' => 'Total dana minimal Rp1.',
        ]);

        return [(int) ($validated['total_amount'] ?? $validated['approved_amount']), $request->boolean('include_shipping', true), isset($validated['total_amount'])];
    }

    public function approve(Request $request, Refund $refund): JsonResponse
    {
        [$amount, $withShipping, $isTotal] = $this->amountInput($request);
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:300']], ['note.max' => 'Catatan maksimal 300 karakter.']);

        $approved = $this->refunds->approve($refund, $amount, $this->clean($validated['note'] ?? null), $request->user(), $withShipping, $isTotal);

        // Persetujuan sudah tersimpan; Biteship yang gagal tidak membatalkannya. Resi bisa dibuat lagi dari rincian refund.
        $problem = null;
        if ($approved->needsGoodsBack() && $approved->returnShipment?->received_at === null && in_array($approved->returnShipment?->status, RefundReturn::ISSUABLE, true)) {
            try {
                $this->returns->issue($approved, $request->user());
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
        $this->returns->issue($refund, $request->user());

        return $this->success('Return label created.');
    }

    /** Daftar barang retur untuk pemeriksa (Gudang): tanpa nominal, kontak, dan alamat pelanggan (D-041). */
    public function returns(Request $request): JsonResponse
    {
        $done = $request->boolean('done');
        $search = $request->string('search')->trim()->toString();

        $page = RefundReturn::with('refund.order:id,order_number,customer_name', 'refund.items.orderItem')
            ->when($done, fn ($query) => $query->whereNotNull('received_at'), fn ($query) => $query->whereNull('received_at')->whereHas('refund', fn ($refund) => $refund->returning()))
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
                ...$return->only(['courier_label', 'waybill_id', 'status', 'received_at', 'received_condition', 'received_note']),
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
            ...$return->only(['courier_label', 'payer', 'status', 'waybill_id', 'issued_at', 'expires_at', 'received_at', 'received_condition', 'received_note']),
            'received_by' => $return->receivedBy?->name,
            // Sama seperti RefundDetail: pemeriksa pertama, atau Admin Toko yang memutuskan ulang barang bermasalah.
            'can_check' => $refund->sendingBack() && ($return->received_at === null || ($return->received_condition === 'problem' && $request->user()->can('refunds.decide'))),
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
            'failed' => $this->error('Refund lewat Midtrans gagal. Coba lagi, atau transfer manual bila tidak tercatat di Midtrans.', ['refund' => [$refund->fresh()->auto_refund_error ?? 'Midtrans menolak refund.']], 422),
            default => $this->error('Refund lewat Midtrans tidak berlaku untuk pengajuan ini.', [], 422),
        };
    }

    /** Menanyakan status dana ke Midtrans tanpa mengirim refund (D-290). */
    public function refundStatus(Request $request, Refund $refund): JsonResponse
    {
        $outcome = $this->payments->check($refund, $request->user());

        return $outcome === null
            ? $this->error('Cek status Midtrans tidak berlaku untuk pengajuan ini.', [], 422)
            : $this->success('Refund status checked.', ['outcome' => $outcome]);
    }

    /** @return array<string, mixed> */
    private function row(Refund $refund): array
    {
        // Belum diputuskan: perkiraan bila seluruh nilai yang diminta disetujui (D-270).
        $estimate = $refund->isOpen() ? $this->refunds->breakdown($refund, $refund->requested_amount) : null;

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
            'estimate' => $estimate,
            'total_refund' => $estimate['total'] ?? $refund->totalRefund(),
            'due_at' => $refund->due_at,
            // Barang ditunggu: sudah disetujui, atau resinya terbit saat diajukan (D-294).
            'sending_back' => $refund->sendingBack() && $refund->goodsBackProblem() !== null,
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
