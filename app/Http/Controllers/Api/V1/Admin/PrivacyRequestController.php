<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\PrivacyRequest;
use App\Models\User;
use App\Services\PrivacyService;
use App\Support\Impersonation;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Permintaan data pribadi (D-186). Memproses: Super Admin (`privacy.manage`). Mencatat atas nama pelanggan lewat CS:
 * pemegang `customers.view` setelah memeriksa identitas pelanggan.
 */
class PrivacyRequestController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $status = in_array($request->query('status'), ['pending', 'done'], true) ? $request->query('status') : 'pending';

        $items = PrivacyRequest::with(['user:id,public_id', 'recorder:id,name', 'decider:id,name'])
            ->when($status === 'pending', fn ($q) => $q->where('status', PrivacyRequest::PENDING)->orderBy('due_at'), fn ($q) => $q->where('status', '!=', PrivacyRequest::PENDING)->latest('id'))
            ->limit(100)->get()
            ->map(fn (PrivacyRequest $r) => [
                'id' => $r->public_id,
                'type' => $r->type,
                'status' => $r->status,
                'customer' => $r->customer_label,
                'customer_id' => $r->user?->public_id,
                'channel' => $r->channel,
                'note' => $r->note,
                'recorded_by' => $r->recorder?->name,
                'decided_by' => Impersonation::actorName($r->decider, $r, ['privacy.exported', 'privacy.erased', 'privacy.rejected']),
                'decision_note' => $r->decision_note,
                'created_at' => $r->created_at?->toIso8601String(),
                'due_at' => $r->due_at->toIso8601String(),
                'overdue' => $r->status === PrivacyRequest::PENDING && $r->due_at->isPast(),
                'completed_at' => $r->completed_at?->toIso8601String(),
            ]);

        return $this->success('Privacy requests retrieved.', ['items' => $items]);
    }

    public function record(Request $request, User $user, PrivacyService $privacy): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:'.PrivacyRequest::EXPORT.','.PrivacyRequest::ERASE],
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ], ['note.required' => 'Tulis cara identitas pelanggan diperiksa.']);

        $privacy->request($user, $data['type'], 'cs', $data['note'], $request->user());

        return $this->success('Privacy request recorded.', [], 201);
    }

    public function process(Request $request, PrivacyRequest $privacyRequest, PrivacyService $privacy): JsonResponse
    {
        $privacyRequest->type === PrivacyRequest::EXPORT
            ? $privacy->export($privacyRequest, $request->user())
            : $privacy->erase($privacyRequest, $request->user());

        return $this->success($privacyRequest->type === PrivacyRequest::EXPORT ? 'Salinan data dibuat. Pelanggan bisa mengunduhnya dari halaman Akun selama 7 hari.' : 'Akun dihapus dan data pesanan disamarkan.');
    }

    public function reject(Request $request, PrivacyRequest $privacyRequest, PrivacyService $privacy): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']], ['note.required' => 'Alasan penolakan wajib diisi.']);
        $privacy->reject($privacyRequest, $data['note'], $request->user());

        return $this->success('Permintaan ditolak.');
    }
}
