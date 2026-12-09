<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\SessionArea;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * D-207: sesi toko hanya untuk pelanggan. Staf yang masih membawa cookie toko (sesi dari sebelum pemisahan, atau akun yang baru
 * diberi role) menjadi tamu di toko; sesi dashboard-nya tidak tersentuh.
 */
class KeepStaffOutOfStoreSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if ($user instanceof User && ! SessionArea::isAdmin($request) && $user->roles->isNotEmpty()) {
            // Hanya sesi ini; token CSRF tidak diganti supaya permintaan yang sedang berjalan tidak menjadi 419.
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->migrate(true);
        }

        return $next($request);
    }
}
