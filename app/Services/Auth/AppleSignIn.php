<?php

namespace App\Services\Auth;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sign in with Apple untuk aplikasi iPhone (D-224). Kunci .p8 ada di server di luar repo (`APPLE_SIGN_IN_KEY_PATH`) dan hanya
 * dipakai menandatangani client secret. Refresh token dari penukaran kode disimpan terenkripsi, karena Apple mewajibkan aplikasi
 * mencabut akses saat akun dihapus.
 */
class AppleSignIn
{
    private const TOKEN_URL = 'https://appleid.apple.com/auth/token';

    private const REVOKE_URL = 'https://appleid.apple.com/auth/revoke';

    public static function enabled(): bool
    {
        return filled(config('services.mobile_app.ios_bundle_id'));
    }

    /** Penukaran kode dan pencabutan butuh Team ID, Key ID, dan berkas kunci. */
    public static function canExchange(): bool
    {
        $path = (string) config('services.mobile_app.apple_key_path');

        return filled(config('services.mobile_app.apple_team_id')) && filled(config('services.mobile_app.apple_key_id')) && $path !== '' && is_readable($path);
    }

    /** Menukar authorization code sekali pakai dengan refresh token. Null bila tidak dikonfigurasi atau ditolak Apple. */
    public function refreshToken(string $code): ?string
    {
        if (! self::canExchange() || $code === '' || strlen($code) > 512) {
            return null;
        }

        try {
            $response = Http::asForm()->timeout(8)->post(self::TOKEN_URL, [
                'client_id' => config('services.mobile_app.ios_bundle_id'),
                'client_secret' => $this->clientSecret(),
                'code' => $code,
                'grant_type' => 'authorization_code',
            ]);
        } catch (Throwable $e) {
            Log::warning('Apple token exchange failed', ['error' => $e::class]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('Apple token exchange rejected', ['status' => $response->status()]);

            return null;
        }

        return $response->json('refresh_token') ?: null;
    }

    /** Mencabut akses aplikasi di Apple ID pengguna. Galat dicatat tanpa token; penghapusan akun tetap berjalan. */
    public function revoke(?string $refreshToken): bool
    {
        if (blank($refreshToken) || ! self::canExchange()) {
            return false;
        }

        try {
            $response = Http::asForm()->timeout(8)->post(self::REVOKE_URL, [
                'client_id' => config('services.mobile_app.ios_bundle_id'),
                'client_secret' => $this->clientSecret(),
                'token' => $refreshToken,
                'token_type_hint' => 'refresh_token',
            ]);

            return $response->successful();
        } catch (Throwable $e) {
            Log::warning('Apple token revoke failed', ['error' => $e::class]);

            return false;
        }
    }

    /** Dipanggil sebelum akun dihapus: refresh token dibaca dulu, pencabutan setelah transaksi selesai. */
    public function revokeFor(User $user): bool
    {
        return $this->revoke($user->apple_refresh_token);
    }

    /** Client secret: JWT ES256 berumur pendek yang ditandatangani kunci .p8. */
    private function clientSecret(): string
    {
        return JWT::encode([
            'iss' => config('services.mobile_app.apple_team_id'),
            'iat' => time(),
            'exp' => time() + 300,
            'aud' => 'https://appleid.apple.com',
            'sub' => config('services.mobile_app.ios_bundle_id'),
        ], (string) file_get_contents((string) config('services.mobile_app.apple_key_path')), 'ES256', (string) config('services.mobile_app.apple_key_id'));
    }
}
