<?php

namespace App\Http\Middleware;

use App\Services\SiteLock;
use App\Support\InApp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/** Gerbang password situs (D-162). Global dan tertutup secara bawaan: alamat baru ikut terkunci kecuali didaftarkan di OPEN. */
class EnsureSiteUnlocked
{
    /** Admin punya login dan MFA sendiri; webhook, Hermes, dan cek kesehatan dipanggil mesin dan punya pengaman sendiri. */
    private const OPEN = [
        'up', 'akses',
        'login', 'lupa-kata-sandi', 'admin', 'admin/*',
        'sanctum/csrf-cookie', 'api/v1/admin/*', 'api/v1/auth/login', 'api/v1/auth/logout', 'api/v1/auth/user', 'api/v1/auth/session', 'api/v1/auth/mfa/*', 'api/v1/settings/public',
        'api/v1/health', 'api/v1/webhooks/*', 'api/v1/integrations/*',
        // Link preview Studio Video: dijaga token rahasia 64 heksa, berlaku 7 hari, bisa dicabut.
        'lihat/*',
        // Berkas verifikasi tautan langsung aplikasi (D-224): dibaca Google dan Apple tanpa cookie, isinya publik.
        '.well-known/assetlinks.json', '.well-known/apple-app-site-association',
        // Manifest PWA toko (D-144): browser mengambilnya tanpa cookie, jadi tim tidak bisa memasang PWA toko selama terkunci. Isinya nama, ikon, warna.
        'manifest.webmanifest',
        // S&K dan Kebijakan Privasi (`/kontak#syarat`, `#privasi`) wajib bisa dibuka reviewer app TikTok/Instagram (D-248).
        'kontak',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is(...self::OPEN) || ! SiteLock::enabled()) {
            return $next($request);
        }

        if (SiteLock::unlocked($request->cookie(SiteLock::COOKIE))) {
            $response = $next($request);
        } elseif ($request->is('api/*')) {
            $response = response()->json(['success' => false, 'message' => 'site_locked', 'errors' => []], 401);
        } elseif (! InApp::is($request) && ($comingSoon = config('security.site_lock_redirect'))) {
            // Aplikasi toko (D-224) tidak ikut ke Segera Hadir: host lain dibuka Capacitor di browser luar. Tetap ke /akses di bawah.
            // Tanpa noindex: redirect sementara ke halaman Segera Hadir, supaya hasil Google untuk alamat ini tidak dibuang.
            return redirect()->away($comingSoon, 302)->header('Cache-Control', 'no-store, private');
        } else {
            // Dialihkan, bukan dirender di sini: middleware global berjalan sebelum sesi dimulai, jadi @csrf di formulir akan kosong (419).
            $response = redirect('/akses?'.http_build_query(['next' => $request->getRequestUri()]));
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    public static function applyLocale(Request $request): void
    {
        App::setLocale($request->cookie(SetStoreContext::COOKIE) === 'en' ? 'en' : 'id');
    }
}
