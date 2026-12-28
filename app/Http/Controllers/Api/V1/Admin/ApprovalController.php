<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Services\ApprovalService;
use App\Support\Impersonation;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Antrean persetujuan dua orang (D-186). Pemutus: `approvals.decide` (Pemilik, Super Admin). Semua staf melihat permintaannya
 * sendiri; pemutus melihat semua.
 */
class ApprovalController extends Controller
{
    use ApiResponse;

    public function index(Request $request, ApprovalService $approvals): JsonResponse
    {
        $approvals->expireDue();
        $user = $request->user();
        $status = in_array($request->query('status'), ['pending', 'done'], true) ? $request->query('status') : 'pending';

        $items = ApprovalRequest::with(['requester:id,name', 'decider:id,name'])
            ->when(! $user->can('approvals.decide'), fn ($q) => $q->where('requested_by_user_id', $user->id))
            ->when($status === 'pending', fn ($q) => $q->where('status', ApprovalRequest::PENDING), fn ($q) => $q->where('status', '!=', ApprovalRequest::PENDING))
            ->latest('id')->limit(100)->get()
            ->map(fn (ApprovalRequest $a) => [
                'id' => $a->public_id,
                'type' => $a->type,
                'type_label' => ApprovalService::TYPES[$a->type] ?? $a->type,
                'summary' => $a->summary,
                'status' => $a->status,
                'requester' => $a->requester?->name,
                'decider' => Impersonation::actorName($a->decider, $a, ['approval.approved', 'approval.rejected', 'approval.failed']),
                'decision_note' => $a->decision_note,
                'error' => $a->error,
                'mine' => $a->requested_by_user_id === $user->id,
                'created_at' => $a->created_at?->toIso8601String(),
                'decided_at' => $a->decided_at?->toIso8601String(),
                'expires_at' => $a->expires_at->toIso8601String(),
            ]);

        return $this->success('Approvals retrieved.', ['items' => $items, 'can_decide' => $user->can('approvals.decide')]);
    }

    public function decide(Request $request, ApprovalRequest $approval, ApprovalService $approvals): JsonResponse
    {
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:255', 'required_if:approve,false'],
        ], ['note.required_if' => 'Alasan penolakan wajib diisi.']);

        $result = $approvals->decide($approval, (bool) $data['approve'], $data['note'] ?? null, $request->user());

        return $this->success(match ($result->status) {
            ApprovalRequest::APPROVED => 'Disetujui dan dijalankan.',
            ApprovalRequest::REJECTED => 'Ditolak.',
            default => 'Disetujui tetapi gagal dijalankan: '.$result->error,
        }, ['status' => $result->status, 'error' => $result->error]);
    }
}
