<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\SessionService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sesi aktif semua staf (D-185): hanya Super Admin (`users.manage`). Token sesi turunan HMAC, bukan ID sesi asli.
 */
class StaffSessionController extends Controller
{
    use ApiResponse;

    public function index(Request $request, SessionService $sessions): JsonResponse
    {
        return $this->success('Staff sessions retrieved.', [
            'supported' => $sessions->supported(),
            'items' => $sessions->staffSessions($request->session()->getId()),
        ]);
    }

    public function destroy(Request $request, string $token, SessionService $sessions): JsonResponse
    {
        if (! $sessions->revokeStaff($request->user(), $token, $request->session()->getId())) {
            return $this->error('Sesi tidak ditemukan atau sedang Anda pakai.', [], 404);
        }

        return $this->success('Session revoked.');
    }
}
