<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API admin hanya untuk staf (akun yang punya role). Dijalankan sebelum binding model (lihat prioritas di
 * bootstrap/app.php), jadi pelanggan selalu dijawab 403, baik datanya ada maupun tidak. Izin per rute tetap diperiksa.
 */
class EnsureStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->roles()->exists()) {
            return response()->json(['success' => false, 'message' => 'User does not have the right roles or permissions.', 'errors' => []], 403);
        }

        return $next($request);
    }
}
