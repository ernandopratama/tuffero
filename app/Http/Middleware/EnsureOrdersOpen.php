<?php

namespace App\Http\Middleware;

use App\Services\SiteLock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Kunci pemesanan (D-304): menolak pesanan baru dan klaim voucher. Pesanan yang sudah ada tidak melewati middleware ini. */
class EnsureOrdersOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        if (SiteLock::ordersLocked($request)) {
            return response()->json(['success' => false, 'message' => 'orders_locked', 'errors' => []], 403);
        }

        return $next($request);
    }
}
