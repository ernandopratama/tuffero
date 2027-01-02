<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureSiteUnlocked;
use App\Services\SiteLock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SiteLockController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        if (! (SiteLock::enabled() || SiteLock::ordersLockOn()) || SiteLock::unlocked($request->cookie(SiteLock::COOKIE))) {
            return redirect('/');
        }

        EnsureSiteUnlocked::applyLocale($request);

        return response()->view('lock.index', ['next' => self::safeNext($request->query('next')), 'error' => null], 401)
            ->header('Cache-Control', 'no-store, private');
    }

    public function unlock(Request $request): Response|RedirectResponse
    {
        EnsureSiteUnlocked::applyLocale($request);
        $next = self::safeNext($request->input('next'));
        $password = $request->input('password');

        if (! is_string($password) || strlen($password) > 200 || ! SiteLock::matches($password)) {
            return response()->view('lock.index', ['next' => $next, 'error' => __('lock.wrong')], 422);
        }

        return redirect($next)->withCookie(SiteLock::cookie($request->isSecure()));
    }

    /** Hanya path di situs ini: "//host", "\", spasi, dan karakter kontrol ditolak supaya tidak menjadi open redirect. */
    private static function safeNext(mixed $next): string
    {
        return is_string($next) && preg_match('#^/(?!/)[\x21-\x22\x24-\x5B\x5D-\x7E]*$#D', $next) && ! str_starts_with($next, '/akses') ? $next : '/';
    }
}
