<?php

namespace App\Http\Middleware;

use App\Services\AccountCompletion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * customer: halaman akun hanya untuk pelanggan; tamu ke /masuk, staf ke /admin.
 * guest: pelanggan atau staf yang sudah masuk tidak perlu melihat formulir masuk atau daftar lagi; akun lengkap dan staf ke beranda, akun belum lengkap ke /akun.
 */
class RedirectForStoreAccount
{
    public function __construct(private AccountCompletion $completion) {}

    public function handle(Request $request, Closure $next, string $mode): Response
    {
        $user = $request->user();

        if ($mode === 'guest') {
            if (! $user) {
                return $next($request);
            }

            return redirect($this->completion->destinationAfterLogin($user, $request));
        }

        if (! $user) {
            return redirect('/masuk');
        }

        return $user->roles()->exists() ? redirect('/admin') : $next($request);
    }
}
