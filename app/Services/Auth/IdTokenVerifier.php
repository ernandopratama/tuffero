<?php

namespace App\Services\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Memeriksa ID token OpenID Connect dari login native aplikasi (Google dan Apple, D-224): tanda tangan RS256 dengan kunci publik
 * penyedia (JWKS), penerbit, audience, masa berlaku, dan nonce. Token yang sama tidak bisa dipakai dua kali.
 */
class IdTokenVerifier
{
    public const GOOGLE = ['jwks' => 'https://www.googleapis.com/oauth2/v3/certs', 'issuers' => ['https://accounts.google.com', 'accounts.google.com']];

    public const APPLE = ['jwks' => 'https://appleid.apple.com/auth/keys', 'issuers' => ['https://appleid.apple.com']];

    /**
     * @param  array{jwks: string, issuers: list<string>}  $provider
     * @param  list<string>  $audiences
     * @param  string|null  $nonce  nonce mentah dari sesi; klaim nonce boleh berisi nilai mentah atau SHA-256 heksanya
     * @return array<string, mixed>|null klaim token, atau null bila tidak sah
     */
    public function verify(string $token, array $provider, array $audiences, ?string $nonce): ?array
    {
        $audiences = array_values(array_filter($audiences));
        if ($audiences === [] || strlen($token) > 4096) {
            return null;
        }

        try {
            JWT::$leeway = 60;
            $claims = (array) JWT::decode($token, JWK::parseKeySet($this->keys($provider['jwks'], $token), 'RS256'));
        } catch (Throwable) {
            return null;
        }

        $aud = (array) ($claims['aud'] ?? []);
        if (! in_array($claims['iss'] ?? null, $provider['issuers'], true) || array_intersect($aud, $audiences) === [] || blank($claims['sub'] ?? null)) {
            return null;
        }

        if ($nonce !== null && ! in_array($claims['nonce'] ?? null, [$nonce, hash('sha256', $nonce)], true)) {
            return null;
        }

        // Sekali pakai: token yang tercegat tidak bisa diputar ulang selama masa berlakunya.
        if (! Cache::add('id-token-used:'.hash('sha256', $token), true, max(60, (int) ($claims['exp'] ?? 0) - time() + 60))) {
            return null;
        }

        return $claims;
    }

    /** Klaim boolean dari penyedia bisa berupa true atau "true" (Apple). */
    public static function truthy(mixed $value): bool
    {
        return $value === true || $value === 'true';
    }

    /** @return array<string, mixed> JWKS penyedia, disimpan 6 jam; diambil ulang sekali bila kid token belum dikenal (rotasi kunci). */
    private function keys(string $url, string $token): array
    {
        $kid = json_decode((string) base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true)['kid'] ?? null;
        $fetch = fn () => Http::timeout(5)->retry(2, 200)->get($url)->throw()->json();
        $jwks = Cache::remember('jwks:'.md5($url), now()->addHours(6), $fetch);

        if ($kid && ! collect($jwks['keys'] ?? [])->contains('kid', $kid) && Cache::add('jwks-refresh:'.md5($url), true, 60)) {
            $jwks = $fetch();
            Cache::put('jwks:'.md5($url), $jwks, now()->addHours(6));
        }

        return $jwks;
    }
}
