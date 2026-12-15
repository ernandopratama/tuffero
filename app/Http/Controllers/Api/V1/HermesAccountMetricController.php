<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SocialMetricService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Metrik akun media sosial untuk Hermes Agent (D-151), hanya baca, dijaga token baca khusus (HermesToken:read) yang sama
 * dengan metrik konten. Berisi angka akun per platform dan periode; tanpa catatan tes, catatan internal, pencatat, atau
 * demografi. Hermes tidak mengambil data dari TikTok atau Instagram: isinya catatan manual tim di dashboard.
 */
class HermesAccountMetricController extends Controller
{
    public function __invoke(Request $request, SocialMetricService $metrics): JsonResponse
    {
        $days = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:'.HermesMetricController::MAX_DAYS],
        ])['days'] ?? HermesMetricController::DEFAULT_DAYS;

        return response()->json(['success' => true, 'message' => 'Account metrics retrieved.', 'data' => $metrics->export((int) $days)]);
    }
}
