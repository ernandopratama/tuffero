<?php

namespace App\Services\Social;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * TikTok Display API (Login Kit), akun TikTok milik Tuffero. Scope `user.info.basic`, `user.info.stats`, `video.list`:
 * membaca, tidak bisa memposting. Display API tidak menyediakan profile views, reach, atau watch time; angka itu tetap
 * diisi manual.
 *
 * shortcut: alamat endpoint dan bentuk respons mengikuti dokumentasi TikTok per 12 Des 2026, belum diuji dengan akun asli;
 * cek ulang setelah app TikTok disetujui (lihat docs/integrations/SOCIAL_API_SETUP.md).
 */
class TikTokClient implements SocialPlatformClient
{
    private const SCOPES = 'user.info.basic,user.info.stats,video.list';

    private const TOKEN_URL = 'https://open.tiktokapis.com/v2/oauth/token/';

    public function configured(): bool
    {
        return filled(config('services.tiktok.client_key')) && filled(config('services.tiktok.client_secret'));
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return 'https://www.tiktok.com/v2/auth/authorize/?'.http_build_query([
            'client_key' => config('services.tiktok.client_key'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'state' => $state,
        ]);
    }

    public function exchangeCode(string $code, string $redirectUri): array
    {
        $token = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri]);
        $user = $this->user($token['access_token'], 'open_id,display_name');

        return [
            'account_id' => (string) ($token['open_id'] ?? $user['open_id'] ?? ''),
            'username' => isset($user['display_name']) ? (string) $user['display_name'] : null,
            'access_token' => $token['access_token'],
            'refresh_token' => $token['refresh_token'] ?? null,
            'expires_in' => $token['expires_in'] ?? null,
            'refresh_expires_in' => $token['refresh_expires_in'] ?? null,
            'scopes' => isset($token['scope']) ? (string) $token['scope'] : self::SCOPES,
        ];
    }

    public function refresh(string $accessToken, ?string $refreshToken): array
    {
        if (! $refreshToken) {
            throw new SocialPlatformException('TikTok: refresh token tidak ada', true);
        }
        $token = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);

        return ['access_token' => $token['access_token'], 'refresh_token' => $token['refresh_token'] ?? $refreshToken, 'expires_in' => $token['expires_in'] ?? null, 'refresh_expires_in' => $token['refresh_expires_in'] ?? null];
    }

    public function refreshBeforeHours(): int
    {
        // Token akses hanya 24 jam: selalu diperbarui sebelum sinkron harian.
        return 25;
    }

    public function accountMetrics(string $accessToken, string $accountId, CarbonImmutable $day): array
    {
        // Display API hanya memberi angka saat ini, bukan per hari; dicatat untuk hari sinkron.
        $user = $this->user($accessToken, 'open_id,follower_count,likes_count');
        if (! isset($user['follower_count'])) {
            throw new SocialPlatformException('TikTok: followers tidak tersedia');
        }

        return array_filter(['followers_total' => (int) $user['follower_count'], 'account_likes_total' => isset($user['likes_count']) ? (int) $user['likes_count'] : null], fn ($v) => $v !== null);
    }

    /**
     * Video publik akun sendiri yang diunggah sejak `$since`, terbaru dulu (Display API `video.list`, 20 per halaman).
     *
     * @return list<array{id: string, title: ?string, share_url: ?string, posted_at: ?CarbonImmutable, views: int, likes: int, comments: int, shares: int}>
     */
    public function videos(string $accessToken, CarbonImmutable $since): array
    {
        $out = [];
        $cursor = null;
        // shortcut: berhenti di 10 halaman (200 video); naikkan bila Tuffero mengunggah lebih dari itu dalam rentang.
        for ($page = 0; $page < 10; $page++) {
            $data = $this->json(fn () => Http::withToken($accessToken)
                ->withQueryParameters(['fields' => 'id,create_time,title,video_description,share_url,view_count,like_count,comment_count,share_count'])
                ->post('https://open.tiktokapis.com/v2/video/list/', array_filter(['max_count' => 20, 'cursor' => $cursor], fn ($v) => $v !== null)));
            $code = $data['error']['code'] ?? 'ok';
            if ($code !== 'ok') {
                throw new SocialPlatformException('TikTok: '.$code, $code === 'access_token_invalid');
            }

            foreach ($data['data']['videos'] ?? [] as $video) {
                if ((int) ($video['create_time'] ?? 0) < $since->timestamp) {
                    return $out;
                }
                $out[] = [
                    'id' => (string) $video['id'],
                    'title' => mb_substr(trim((string) (($video['title'] ?? '') ?: ($video['video_description'] ?? ''))), 0, 300) ?: null,
                    'share_url' => isset($video['share_url']) ? mb_substr((string) $video['share_url'], 0, 500) : null,
                    'posted_at' => isset($video['create_time']) ? CarbonImmutable::createFromTimestamp((int) $video['create_time']) : null,
                    'views' => (int) ($video['view_count'] ?? 0),
                    'likes' => (int) ($video['like_count'] ?? 0),
                    'comments' => (int) ($video['comment_count'] ?? 0),
                    'shares' => (int) ($video['share_count'] ?? 0),
                ];
            }
            if (empty($data['data']['has_more'])) {
                break;
            }
            $cursor = $data['data']['cursor'] ?? null;
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $params
     * @return array{access_token: string, refresh_token?: string, open_id?: string, expires_in?: int, refresh_expires_in?: int, scope?: string}
     */
    private function token(array $params): array
    {
        $data = $this->json(fn () => Http::asForm()->post(self::TOKEN_URL, ['client_key' => config('services.tiktok.client_key'), 'client_secret' => config('services.tiktok.client_secret'), ...$params]));
        if (empty($data['access_token'])) {
            throw new SocialPlatformException('TikTok: '.(is_string($data['error'] ?? null) ? $data['error'] : 'respons token tidak lengkap'), ($data['error'] ?? null) === 'invalid_grant');
        }

        return [
            'access_token' => (string) $data['access_token'],
            ...array_filter([
                'refresh_token' => isset($data['refresh_token']) ? (string) $data['refresh_token'] : null,
                'open_id' => isset($data['open_id']) ? (string) $data['open_id'] : null,
                'expires_in' => isset($data['expires_in']) ? (int) $data['expires_in'] : null,
                'refresh_expires_in' => isset($data['refresh_expires_in']) ? (int) $data['refresh_expires_in'] : null,
                'scope' => isset($data['scope']) ? (string) $data['scope'] : null,
            ], fn ($v) => $v !== null),
        ];
    }

    /** @return array<string, mixed> */
    private function user(string $accessToken, string $fields): array
    {
        $data = $this->json(fn () => Http::withToken($accessToken)->get('https://open.tiktokapis.com/v2/user/info/', ['fields' => $fields]));
        $code = $data['error']['code'] ?? 'ok';
        if ($code !== 'ok') {
            throw new SocialPlatformException('TikTok: '.$code, $code === 'access_token_invalid');
        }

        return (array) ($data['data']['user'] ?? []);
    }

    /**
     * @param  callable(): Response  $send
     * @return array<string, mixed>
     */
    private function json(callable $send): array
    {
        try {
            $response = $send();
        } catch (ConnectionException) {
            throw new SocialPlatformException('TikTok: tidak terhubung');
        }
        if ($response->failed()) {
            $code = $response->json('error.code');

            throw new SocialPlatformException('TikTok: HTTP '.$response->status().(is_string($code) ? " ({$code})" : ''), $response->status() === 401 || $code === 'access_token_invalid');
        }

        return (array) $response->json();
    }
}
