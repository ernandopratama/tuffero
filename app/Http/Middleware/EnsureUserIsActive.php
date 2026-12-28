<?php

namespace App\Http\Middleware;

use App\Support\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akun yang dinonaktifkan langsung kehilangan sesinya, walaupun sudah login. D-285: begitu juga sesi staf yang dipakai
 * Super Admin, bila akses Super Admin itu dicabut.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && (! $request->user()->is_active || Impersonation::revoked($request))) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['success' => false, 'message' => 'Unauthenticated.', 'errors' => []], 401);
        }

        return $next($request);
    }
}
