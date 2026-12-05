<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeadersMiddleware
{
    /**
     * CSP yang benar-benar ditegakkan. Masih longgar (SEC-02); jangan diperketat sebelum laporan Report-Only di bawah bersih.
     */
    private const CSP = "default-src 'self' 'unsafe-inline' 'unsafe-eval' data: blob: https: http:; connect-src 'self' ws: wss: http: https: data: blob:; img-src 'self' data: blob: https: http:;";

    /**
     * Calon CSP ketat (PROPOSED, hanya Report-Only): pelanggaran tampil di konsol DevTools tanpa memblokir apa pun.
     * Tanpa 'unsafe-eval'; skrip inline hanya dengan nonce. style-src masih 'unsafe-inline' karena atribut style di Blade.
     * Daftar host dari kode (snap.js, iframe DOKU, Turnstile, YouTube, Google Maps, Nominatim); host yang dimuat snap.js
     * atau DOKU sendiri belum diverifikasi dan akan terlihat sebagai pelanggaran di konsol.
     */
    private const CSP_REPORT_ONLY = [
        'default-src' => "'self'",
        'script-src' => "'self' {nonce} https://app.midtrans.com https://app.sandbox.midtrans.com https://challenges.cloudflare.com https://www.youtube.com",
        'style-src' => "'self' 'unsafe-inline'",
        'img-src' => "'self' data: blob: https:",
        'font-src' => "'self' data:",
        'connect-src' => "'self' https://nominatim.openstreetmap.org https://api.midtrans.com https://api.sandbox.midtrans.com https://challenges.cloudflare.com",
        'frame-src' => "'self' https://app.midtrans.com https://app.sandbox.midtrans.com https://*.doku.com https://challenges.cloudflare.com https://www.youtube.com https://www.youtube-nocookie.com https://www.google.com",
        'worker-src' => "'self'",
        'manifest-src' => "'self'",
        'object-src' => "'none'",
        'base-uri' => "'self'",
        'form-action' => "'self'",
        'frame-ancestors' => "'self'",
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // Cadangan bila Cloudflare "Always Use HTTPS" atau redirect Nginx terlewat. Hanya GET/HEAD: POST yang dialihkan
        // kehilangan isinya. Di belakang Cloudflare mode Flexible ini berulang tanpa akhir, jadi wajib Full (strict).
        if (app()->isProduction() && ! $request->isSecure() && $request->isMethodCacheable()) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        Vite::useCspNonce();

        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Halaman yang butuh kebijakan lebih ketat (link preview Studio Video: no-referrer) boleh menyetelnya sendiri.
        if (! $response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        // Lokasi dipakai pemilih alamat checkout; kamera, mikrofon, dan USB tidak dipakai di mana pun.
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(self), usb=(), browsing-topics=()');
        $response->headers->set('Content-Security-Policy', self::CSP);
        $response->headers->set('Content-Security-Policy-Report-Only', $this->reportOnlyPolicy());

        $maxAge = (int) config('security.hsts_max_age');
        if ($maxAge > 0 && app()->isProduction() && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', "max-age={$maxAge}");
        }

        return $response;
    }

    private function reportOnlyPolicy(): string
    {
        $nonce = "'nonce-".Vite::cspNonce()."'";
        $policy = self::CSP_REPORT_ONLY;

        // Server Vite dev (npm run dev) memuat CSS, font, dan HMR websocket dari origin lain. Tanpa ini konsol lokal
        // penuh pelanggaran palsu. Tidak pernah berlaku di production.
        if (! app()->isProduction() && Vite::isRunningHot()) {
            $dev = rtrim((string) file_get_contents(Vite::hotFile()));
            // CSP tidak menerima alamat IPv6 seperti http://[::1]:5174; untuk itu cukup skemanya (http: dan ws:).
            $source = str_contains($dev, '[') ? strtok($dev, ':').':' : $dev;
            foreach (['script-src', 'style-src', 'img-src', 'font-src'] as $directive) {
                $policy[$directive] .= ' '.$source;
            }
            $policy['connect-src'] .= ' '.$source.' '.preg_replace('#^http#', 'ws', $source);
        }

        return collect($policy)
            ->map(fn (string $value, string $directive) => $directive.' '.str_replace('{nonce}', $nonce, $value))
            ->implode('; ');
    }
}
