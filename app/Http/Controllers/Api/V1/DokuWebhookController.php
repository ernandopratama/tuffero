<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DokuService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Notifikasi HTTP DOKU (BR-11, D-169). Tanpa sesi dan CSRF; keaslian dibuktikan header Signature atas isi mentah.
 * Tetap aktif walau saklar sedang di Midtrans, untuk pembayaran DOKU yang masih berjalan.
 */
class DokuWebhookController extends Controller
{
    public function __invoke(Request $request, DokuService $doku): JsonResponse
    {
        $accepted = $doku->handleNotification(
            [
                'client_id' => $request->header('Client-Id'),
                'request_id' => $request->header('Request-Id'),
                'timestamp' => $request->header('Request-Timestamp'),
                'signature' => $request->header('Signature'),
            ],
            // Request-Target = path Notification URL yang diisi di dashboard DOKU.
            $request->getBaseUrl().$request->getPathInfo(),
            $request->getContent(),
        );

        return $accepted
            ? response()->json(['status' => 'ok'])
            : response()->json(['status' => 'rejected'], 403);
    }
}
