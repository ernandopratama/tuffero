<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use App\Services\ServiceStatsService;
use App\Traits\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use ApiResponse;

    public function index(Request $request, DashboardService $dashboard): JsonResponse
    {
        $data = $dashboard->build($request->user());

        // Akun tanpa role bukan staf; widget lain sudah memeriksa izinnya masing-masing.
        abort_if($data === null, 403);

        return $this->success('Dashboard retrieved.', $data);
    }

    /** Status buka toko di bilah atas, untuk semua staf Tuffero. Admin AKC tidak melihat data Tuffero (D-188). */
    public function storeHours(Request $request, ServiceStatsService $stats): JsonResponse
    {
        abort_unless($request->user()->getRoleNames()->contains(fn (string $role) => $role !== 'admin-akc'), 403);

        return $this->success('Store hours retrieved.', ['store_hours' => $stats->storeHours(CarbonImmutable::now())]);
    }
}
