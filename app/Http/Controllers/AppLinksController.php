<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * Berkas verifikasi tautan langsung aplikasi toko (D-224). Link toko yang dibuka di HP dengan aplikasi terpasang langsung masuk
 * ke aplikasi. Admin, login staf, API, callback login, dan halaman lain di luar daftar tetap terbuka di browser.
 */
class AppLinksController extends Controller
{
    /** Path yang dibuka aplikasi (iOS memakai pola komponen; Android memakai intent-filter di AndroidManifest.xml). */
    public const PATHS = ['/', '/produk', '/produk/*', '/kategori/*', '/promo', '/promo/*', '/voucher', '/keranjang', '/checkout', '/pesanan/*', '/cek-pesanan', '/akun', '/akun/*', '/masuk', '/daftar'];

    public function android(): JsonResponse
    {
        $fingerprints = config('services.mobile_app.android_sha256', []);

        return $this->json($fingerprints === [] ? [] : [[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => config('services.mobile_app.android_package'),
                'sha256_cert_fingerprints' => $fingerprints,
            ],
        ]]);
    }

    public function apple(): JsonResponse
    {
        $team = config('services.mobile_app.apple_team_id');
        if (blank($team)) {
            return $this->json(['applinks' => ['details' => []]]);
        }

        // Bahasa Inggris memakai ?lang=en pada path yang sama, jadi tidak perlu pola terpisah.
        $components = array_map(fn (string $path) => ['/' => $path], self::PATHS);

        return $this->json(['applinks' => ['details' => [[
            'appIDs' => [$team.'.'.config('services.mobile_app.ios_bundle_id')],
            'components' => [
                ['/' => '/admin*', 'exclude' => true],
                ['/' => '/api/*', 'exclude' => true],
                ['/' => '/auth/*', 'exclude' => true],
                ...$components,
            ],
        ]]]]);
    }

    /** @param  array<mixed>  $body */
    private function json(array $body): JsonResponse
    {
        return response()->json($body, 200, ['Cache-Control' => 'public, max-age=3600'], JSON_UNESCAPED_SLASHES);
    }
}
