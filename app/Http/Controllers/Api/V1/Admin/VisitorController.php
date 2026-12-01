<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\VisitorReport;
use App\Support\PermissionCatalog;
use App\Traits\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Halaman Pengunjung (D-184): Super Admin, Pemilik, dan Admin Toko (`visitors.view`). IP lengkap hanya untuk Super Admin.
 */
class VisitorController extends Controller
{
    use ApiResponse;

    public function index(Request $request, VisitorReport $report): JsonResponse
    {
        $today = now(VisitorReport::TZ)->toDateString();
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'to' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today, 'after_or_equal:from'],
        ]);

        $to = $validated['to'] ?? $today;
        $from = $validated['from'] ?? CarbonImmutable::parse($to)->subDays(29)->toDateString();

        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 365) {
            return $this->error('Rentang paling panjang satu tahun.', ['from' => ['range_too_long']], 422);
        }

        return $this->success('Visitors retrieved.', $report->report($from, $to, $request->user()->hasRole(PermissionCatalog::SUPER_ADMIN)));
    }
}
