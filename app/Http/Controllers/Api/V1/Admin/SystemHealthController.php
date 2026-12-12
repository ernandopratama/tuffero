<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\SecurityHealthService;
use App\Services\ServerMetrics;
use App\Services\StuckOrderService;
use App\Services\SystemHealthService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemHealthController extends Controller
{
    use ApiResponse;

    /** Pemeriksaan jalannya sistem untuk halaman Pengaturan. Hanya Super Admin; semua pemeriksaan lokal. */
    /** Tandai galat log yang ada sekarang sudah ditangani (berkas log tidak diubah). */
    public function acknowledgeLog(SystemHealthService $health): JsonResponse
    {
        $health->acknowledgeLogErrors();

        return $this->success('Log errors acknowledged.');
    }

    public function index(SystemHealthService $health, StuckOrderService $stuck, SecurityHealthService $security): JsonResponse
    {
        return $this->success('System health retrieved.', [
            'generated_at' => now()->toIso8601String(),
            'checks' => $health->checks(),
            'stuck_orders' => $stuck->checks(),
            'security' => $security->checks(),
        ]);
    }

    /**
     * Pemakaian server untuk halaman Sistem dan Server (D-213), dibaca ulang tiap 5 detik oleh halaman. Hanya membaca cache
     * dan `server_metrics` yang diisi `server:metrics`; permintaan web tidak membuka /proc.
     */
    public function server(Request $request, ServerMetrics $metrics): JsonResponse
    {
        $range = $request->validate(['range' => ['sometimes', 'string', 'in:'.implode(',', array_keys(ServerMetrics::RANGES))]])['range'] ?? '30m';
        $live = $metrics->live();

        return $this->success('Server metrics retrieved.', [
            'available' => $live !== null,
            'range' => $range,
            'live' => $live,
            'series' => $metrics->series($range),
            'info' => $metrics->info(),
        ]);
    }
}
