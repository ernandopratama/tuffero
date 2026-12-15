<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\SessionLimits;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * D-205: keluarkan akun yang melewati batas tidak aktif atau batas maksimal sejak login.
 * Staf memakai batas role yang dibekukan saat login (SessionLimits::KEY). Sesi staf dari sebelum fitur ini (tanpa kunci) memakai
 * batas tidak aktif bawaan (SessionLimits::IDLE_DEFAULT), tanpa batas maksimal. Pelanggan hanya batas tidak aktif lama, dihitung dari semua permintaan.
 */
class EnforceSessionLimits
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        if (! $user instanceof User || ! $request->hasSession() || ! config('session.enforce_limits')) {
            return $next($request);
        }

        $session = $request->session();
        $now = now()->getTimestamp();
        $limits = $session->get(SessionLimits::KEY);
        if (! is_array($limits)) {
            $staff = $user->roles->isNotEmpty();
            $limits = [
                'idle' => $staff ? SessionLimits::IDLE_DEFAULT : (int) config('session.customer_idle_minutes', 120),
                'max' => null,
                'login_at' => $now,
                'staff' => $staff,
            ];
            $session->put(SessionLimits::KEY, $limits);
        }

        $seen = (int) $session->get(SessionLimits::SEEN, $now);
        $idleOver = $now - $seen > $limits['idle'] * 60;
        $maxOver = $limits['max'] !== null && $now - (int) $limits['login_at'] > $limits['max'] * 60;

        if ($idleOver || $maxOver) {
            if ($limits['staff'] ?? false) {
                AuditLog::record('auth.session_expired', $user, ['reason' => $maxOver ? 'max' : 'idle'], actorId: $user->id);
            }
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'message' => 'Sesi berakhir. Silakan masuk lagi.', 'errors' => ['session' => [$maxOver ? 'max' : 'idle']]], 401);
            }

            // Halaman web lanjut sebagai tamu: toko tampil tanpa akun, dashboard akan meminta masuk lagi.
            return $next($request);
        }

        if (! SessionLimits::isBackground($request)) {
            $session->put(SessionLimits::SEEN, $now);
        }

        return $next($request);
    }
}
