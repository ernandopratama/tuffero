<?php

namespace App\Http\Middleware;

use App\Services\VisitorTracker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Statistik pengunjung toko (D-184). Dicatat setelah halaman terkirim (terminate), jadi pengunjung tidak menunggu penulisan ini.
 */
class RecordVisit
{
    public function __construct(private VisitorTracker $tracker) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            $this->tracker->page($request, $response);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
