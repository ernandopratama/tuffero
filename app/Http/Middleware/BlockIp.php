<?php

namespace App\Http\Middleware;

use App\Models\IpBlock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * D-185: IP yang diblokir Super Admin ditolak di login, checkout, dan kode WhatsApp. Pesan sengaja umum.
 */
class BlockIp
{
    public function handle(Request $request, Closure $next): Response
    {
        if (IpBlock::blocks($request->ip())) {
            return response()->json(['success' => false, 'message' => 'Akses dibatasi.', 'errors' => ['access' => ['ip_blocked']]], 403);
        }

        return $next($request);
    }
}
