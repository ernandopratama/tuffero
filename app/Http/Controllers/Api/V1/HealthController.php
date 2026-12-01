<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SystemHealthService;
use App\Traits\ApiResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HealthController extends Controller
{
    use ApiResponse;

    public function check()
    {
        $status = [
            'status' => 'healthy',
            'timestamp' => now()->toIso8601String(),
            'services' => [
                'database' => 'ok',
                'cache' => 'ok',
            ],
        ];

        try {
            DB::connection()->getPdo();
        } catch (\Exception $e) {
            // Rute publik: pesan galat (host, SQL) hanya masuk log, tidak ke respons.
            $status['services']['database'] = 'error';
            $status['status'] = 'unhealthy';
            Log::error('Health check DB failure: '.$e->getMessage());
        }

        try {
            Cache::put('health_ping', 'pong', 10);
            if (Cache::get('health_ping') !== 'pong') {
                throw new \Exception('Cache read mismatch.');
            }
        } catch (\Exception $e) {
            $status['services']['cache'] = 'error';
            $status['status'] = 'degraded';
            Log::warning('Health check Cache failure: '.$e->getMessage());
        }

        // Untuk monitor uptime eksternal (Better Stack): penjadwal yang berhenti membuat 503, karena saat itu `system:alert`
        // ikut mati dan tidak bisa mengirim email. Hanya ok/stale/unknown; waktu detak tidak ditampilkan. Belum pernah ada detak
        // (cron belum dipasang) = unknown dan tetap 200; itu ditandai di halaman Kesehatan sistem.
        try {
            $beat = (int) Cache::get(SystemHealthService::SCHEDULER_KEY, 0);
            $status['services']['scheduler'] = $beat === 0 ? 'unknown' : (time() - $beat > SystemHealthService::SCHEDULER_STALE ? 'stale' : 'ok');
        } catch (\Throwable) {
            $status['services']['scheduler'] = 'unknown';
        }
        if ($status['services']['scheduler'] === 'stale') {
            $status['status'] = 'unhealthy';
        }

        if ($status['status'] === 'unhealthy') {
            return $this->error("System health evaluation failed ({$status['status']}).", $status, 503);
        }

        return $this->success("System health evaluation completed ({$status['status']}).", $status, 200);
    }
}
