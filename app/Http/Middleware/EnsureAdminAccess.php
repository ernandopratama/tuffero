<?php

namespace App\Http\Middleware;

use App\Services\AdminAccess;
use App\Support\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** D-185: API dashboard menolak staf (selain Super Admin) di luar IP atau jam yang diizinkan. */
class EnsureAdminAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $reason = $request->user() && ! Impersonation::id($request) ? AdminAccess::denial($request->user(), $request) : null;

        if ($reason) {
            return response()->json(['success' => false, 'message' => AdminAccess::MESSAGE, 'errors' => ['access' => [$reason]]], 403);
        }

        return $next($request);
    }
}
