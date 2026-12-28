<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Support\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** D-285: kredensial, profil, sesi, dan notifikasi push staf tidak bisa diubah oleh Super Admin yang masuk sebagai staf itu. */
class BlockWhileImpersonating
{
    private const BLOCKED = ['api/v1/admin/profile*', 'api/v1/admin/push/*', 'api/v1/admin/users*', 'api/v1/admin/staff-sessions*', 'api/v1/account/*', 'api/v1/app/devices*'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && Impersonation::id($request) && $request->is(...self::BLOCKED)) {
            return response()->json(['success' => false, 'message' => 'Tidak bisa dilakukan saat masuk sebagai staf. Kembali ke akun Super Admin dulu.', 'errors' => []], 403);
        }

        $by = Impersonation::id($request);
        $staff = $request->user();
        $response = $next($request);

        // Jaring pengaman: tindakan yang tidak punya entri audit sendiri tetap tercatat sebagai dilakukan Super Admin.
        if ($by && ! $request->isMethodSafe() && $response->isSuccessful()) {
            AuditLog::record('auth.impersonate_action', $staff, ['method' => $request->method(), 'path' => $request->path()], $staff->id);
        }

        return $response;
    }
}
