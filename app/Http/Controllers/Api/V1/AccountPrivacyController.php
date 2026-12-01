<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PrivacyRequest;
use App\Services\PrivacyService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Permintaan data pribadi dari halaman Akun (D-186). Hanya milik akun yang sedang masuk. */
class AccountPrivacyController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        return $this->success('Privacy requests retrieved.', [
            'items' => PrivacyRequest::where('user_id', $request->user()->id)->latest('id')->limit(20)->get()->map(fn (PrivacyRequest $r) => [
                'id' => $r->public_id,
                'type' => $r->type,
                'status' => $r->status,
                'decision_note' => $r->decision_note,
                'created_at' => $r->created_at?->toIso8601String(),
                'due_at' => $r->due_at->toIso8601String(),
                'download' => $r->downloadable(),
                'export_expires_at' => $r->export_expires_at?->toIso8601String(),
            ]),
        ]);
    }

    public function store(Request $request, PrivacyService $privacy): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:'.PrivacyRequest::EXPORT.','.PrivacyRequest::ERASE],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $privacy->request($request->user(), $data['type'], 'account', $data['note'] ?? null);

        return $this->success('Privacy request submitted.', [], 201);
    }

    public function download(Request $request, PrivacyRequest $privacyRequest): StreamedResponse
    {
        abort_unless($privacyRequest->user_id === $request->user()->id && $privacyRequest->downloadable() && Storage::disk('local')->exists($privacyRequest->export_path), 404);

        AuditLog::record('privacy.downloaded', $privacyRequest, [], $request->user()->id);

        return Storage::disk('local')->download($privacyRequest->export_path, 'data-tuffero-'.now('Asia/Jakarta')->format('Ymd').'.json', ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }
}
