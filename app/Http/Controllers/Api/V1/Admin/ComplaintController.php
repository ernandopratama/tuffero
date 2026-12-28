<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Complaint;
use App\Models\Refund;
use App\Services\ComplaintService;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Laporan masalah pelanggan (D-282). `refunds.view` melihat, `refunds.process` (CS) mencatat, membuka form pengajuan, atau menutup. */
class ComplaintController extends Controller
{
    use ApiResponse;

    public function __construct(private ComplaintService $complaints) {}

    public function index(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();
        $status = $request->string('status')->toString();

        $page = Complaint::with('order:id,order_number,customer_name,customer_email,customer_phone', 'openedBy:id,name', 'closedBy:id,name', 'recordedBy:id,name', 'refunds:id,complaint_id,refund_number,customer_choice')
            ->when($status !== '', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('complaint_number', 'like', "%{$search}%")
                ->orWhereHas('order', fn (Builder $order) => $order->where('order_number', 'like', "%{$search}%")->orWhere('customer_name', 'like', "%{$search}%"))))
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Complaint::WAITING])
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->success('Complaints retrieved.', [
            'items' => collect($page->items())->map(fn (Complaint $complaint) => [
                'id' => $complaint->public_id,
                ...$complaint->only(['complaint_number', 'status', 'reason_type', 'message', 'reported_at', 'due_at', 'opened_at', 'expires_at', 'closed_at', 'closed_reason']),
                'is_overdue' => $complaint->isOverdue(),
                'is_expired' => $complaint->isExpired(),
                'order_number' => $complaint->order->order_number,
                'customer_name' => $complaint->order->customer_name,
                'customer_email' => $complaint->order->customer_email,
                'customer_phone' => $complaint->order->customer_phone,
                'recorded_by' => $complaint->recordedBy?->name,
                'opened_by' => $complaint->openedBy?->name,
                'closed_by' => $complaint->closedBy?->name,
                'refunds' => $complaint->refunds->map(fn (Refund $refund) => ['number' => $refund->refund_number, 'choice' => $refund->customer_choice]),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'counts' => Complaint::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:20'],
            'reason_type' => ['required', Rule::in(Refund::NEW_REASONS)],
            'message' => ['required', 'string', 'min:10', 'max:1000'],
            // Waktu WIB dari kolom datetime-local.
            'reported_at' => ['required', 'date_format:Y-m-d\TH:i', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_string($value) && rescue(fn () => now()->parse($value, 'Asia/Jakarta')->isFuture(), false, report: false)) {
                    $fail('Waktu laporan tidak boleh di masa depan.');
                }
            }],
        ], [
            'order_number.required' => 'Isi nomor pesanan.', 'reason_type.required' => 'Pilih jenis masalah.', 'message.required' => 'Isi keluhan pelanggan.',
            'message.min' => 'Keluhan minimal 10 karakter.', 'message.max' => 'Keluhan maksimal 1000 karakter.', 'reported_at.required' => 'Isi waktu pelanggan melapor.',
        ]);
        $validated['order_number'] = strtoupper(trim($validated['order_number']));
        $validated['message'] = trim(strip_tags($validated['message']));

        $complaint = $this->complaints->record($validated, $request->user());

        return $this->success('Complaint recorded.', ['complaint_number' => $complaint->complaint_number], 201);
    }

    public function open(Request $request, Complaint $complaint): JsonResponse
    {
        $complaint = $this->complaints->open($complaint, $request->user());

        return $this->success('Request form opened.', ['status' => $complaint->status, 'expires_at' => $complaint->expires_at]);
    }

    public function close(Request $request, Complaint $complaint): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], [
            'reason.required' => 'Isi alasan penutupan.', 'reason.min' => 'Alasan minimal 5 karakter.', 'reason.max' => 'Alasan maksimal 255 karakter.',
        ]);

        $complaint = $this->complaints->close($complaint, trim(strip_tags($validated['reason'])), $request->user());

        return $this->success('Complaint closed.', ['status' => $complaint->status]);
    }
}
