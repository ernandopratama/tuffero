<?php

namespace App\Services\Social;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Instagram API with Instagram Login (tanpa Facebook Page), akun Professional milik Tuffero. Scope hanya
 * `instagram_business_basic` dan `instagram_business_manage_insights`: membaca, tidak bisa memposting.
 *
 * shortcut: alamat endpoint dan bentuk respons mengikuti dokumentasi Meta per 12 Des 2026, belum diuji dengan akun asli;
 * cek ulang saat app Meta dibuat (lihat docs/integrations/SOCIAL_API_SETUP.md).
 */
class InstagramClient implements SocialPlatformClient
{
    private const SCOPES = 'instagram_business_basic,instagram_business_manage_insights';

    /** Metrik akun harian yang dipetakan ke kolom D-151. `profile_links_taps` sengaja tidak dipakai (bukan tap tautan bio). */
    private const METRICS = ['views' => 'views', 'reach' => 'accounts_reached', 'accounts_engaged' => 'accounts_engaged', 'total_interactions' => 'interactions'];

    public function configured(): bool
    {
        return filled(config('services.instagram.client_id')) && filled(config('services.instagram.client_secret'));
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return 'https://www.instagram.com/oauth/authorize?'.http_build_query([
            'client_id' => config('services.instagram.client_id'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'state' => $state,
        ]);
    }

    public function exchangeCode(string $code, string $redirectUri): array
    {
        $short = $this->json(fn () => Http::asForm()->post('https://api.instagram.com/oauth/access_token', [
            'client_id' => config('services.instagram.client_id'),
            'client_secret' => config('services.instagram.client_secret'),
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]));
        // Token pendek berlaku 1 jam; tukar ke token panjang 60 hari.
        $long = $this->json(fn () => Http::get('https://graph.instagram.com/access_token', [
            'grant_type' => 'ig_exchange_token',
            'client_secret' => config('services.instagram.client_secret'),
            'access_token' => $short['access_token'] ?? '',
        ]));
        $token = (string) ($long['access_token'] ?? '');
        $me = $this->json(fn () => Http::get($this->graph('me'), ['fields' => 'user_id,username', 'access_token' => $token]));

        if ($token === '' || empty($me['user_id'])) {
            throw new SocialPlatformException('Instagram: respons token tidak lengkap');
        }

        return [
            'account_id' => (string) $me['user_id'],
            'username' => isset($me['username']) ? (string) $me['username'] : null,
            'access_token' => $token,
            'refresh_token' => null,
            'expires_in' => isset($long['expires_in']) ? (int) $long['expires_in'] : null,
            'refresh_expires_in' => null,
            'scopes' => self::SCOPES,
        ];
    }

    public function refresh(string $accessToken, ?string $refreshToken): array
    {
        $data = $this->json(fn () => Http::get('https://graph.instagram.com/refresh_access_token', ['grant_type' => 'ig_refresh_token', 'access_token' => $accessToken]));
        if (empty($data['access_token'])) {
            throw new SocialPlatformException('Instagram: respons refresh tidak lengkap');
        }

        return ['access_token' => (string) $data['access_token'], 'refresh_token' => null, 'expires_in' => isset($data['expires_in']) ? (int) $data['expires_in'] : null, 'refresh_expires_in' => null];
    }

    public function refreshBeforeHours(): int
    {
        return 24 * 10;
    }

    public function accountMetrics(string $accessToken, string $accountId, CarbonImmutable $day): array
    {
        $range = ['period' => 'day', 'metric_type' => 'total_value', 'since' => $day->startOfDay()->timestamp, 'until' => $day->addDay()->startOfDay()->timestamp, 'access_token' => $accessToken];
        $out = [];

        $me = $this->json(fn () => Http::get($this->graph('me'), ['fields' => 'followers_count', 'access_token' => $accessToken]));
        if (isset($me['followers_count'])) {
            $out['followers_total'] = (int) $me['followers_count'];
        }

        $insights = $this->json(fn () => Http::get($this->graph($accountId.'/insights'), ['metric' => implode(',', array_keys(self::METRICS)), ...$range]));
        foreach ($insights['data'] ?? [] as $row) {
            $column = self::METRICS[$row['name'] ?? ''] ?? null;
            if ($column !== null && isset($row['total_value']['value'])) {
                $out[$column] = (int) $row['total_value']['value'];
            }
        }

        // Followers bertambah dan berkurang; Meta hanya mengisinya untuk akun dengan minimal 100 followers.
        $follows = $this->json(fn () => Http::get($this->graph($accountId.'/insights'), ['metric' => 'follows_and_unfollows', 'breakdown' => 'follow_type', ...$range]));
        foreach ($follows['data'][0]['total_value']['breakdowns'][0]['results'] ?? [] as $result) {
            $type = $result['dimension_values'][0] ?? null;
            if ($type === 'FOLLOWER') {
                $out['followers_gained'] = (int) $result['value'];
            } elseif ($type === 'NON_FOLLOWER') {
                $out['followers_lost'] = (int) $result['value'];
            }
        }

        if (! isset($out['followers_total'])) {
            throw new SocialPlatformException('Instagram: followers tidak tersedia');
        }

        return $out;
    }

    private function graph(string $path): string
    {
        return 'https://graph.instagram.com/'.config('services.instagram.graph_version').'/'.$path;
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
            throw new SocialPlatformException('Instagram: tidak terhubung');
        }
        if ($response->failed()) {
            // Kode 190 = token tidak berlaku (dicabut, kedaluwarsa, atau kata sandi diganti).
            $code = $response->json('error.code');

            throw new SocialPlatformException('Instagram: HTTP '.$response->status().($code ? " (kode {$code})" : ''), $response->status() === 401 || $code === 190);
        }

        return (array) $response->json();
    }
}
