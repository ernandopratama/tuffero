<?php

namespace App\Services\Social;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Instagram API with Unified Login (D-253): login lewat dialog Facebook dengan konfigurasi (`config_id`) yang hanya
 * meminta `instagram_basic` dan `instagram_manage_insights`, lalu token pengguna sistem (SUAT) dipakai ke
 * graph.facebook.com. Membaca saja, tidak bisa memposting. Kredensial = App ID dan App Secret Meta (bukan Instagram).
 *
 * shortcut: alamat endpoint dan bentuk respons mengikuti dokumentasi Meta per 21 Des 2026, belum diuji dengan akun asli;
 * cek ulang saat pertama menghubungkan (lihat docs/integrations/SOCIAL_API_SETUP.md).
 */
class InstagramClient implements SocialPlatformClient
{
    private const SCOPES = 'instagram_basic,instagram_manage_insights';

    /** Metrik akun harian yang dipetakan ke kolom D-151. `profile_links_taps` sengaja tidak dipakai (bukan tap tautan bio). */
    private const METRICS = ['views' => 'views', 'reach' => 'accounts_reached', 'accounts_engaged' => 'accounts_engaged', 'total_interactions' => 'interactions'];

    public function configured(): bool
    {
        return filled(config('services.instagram.client_id')) && filled(config('services.instagram.client_secret')) && filled(config('services.instagram.config_id'));
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        // Izin diatur di konfigurasi login Meta (config_id), bukan lewat parameter scope.
        return 'https://www.facebook.com/dialog/oauth?'.http_build_query([
            'client_id' => config('services.instagram.client_id'),
            'config_id' => config('services.instagram.config_id'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'state' => $state,
        ]);
    }

    public function exchangeCode(string $code, string $redirectUri): array
    {
        $data = $this->json(fn () => Http::get($this->graph('oauth/access_token'), [
            'client_id' => config('services.instagram.client_id'),
            'client_secret' => config('services.instagram.client_secret'),
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]));
        $token = (string) ($data['access_token'] ?? '');
        // `/me` pada token SUAT adalah pengguna sistem; akun Instagram ada di daftar aset yang diberikan.
        $accounts = $token === '' ? [] : $this->json(fn () => Http::get($this->graph('me/assigned_instagram_accounts'), ['fields' => 'id,username', 'access_token' => $token]));
        $account = $accounts['data'][0] ?? null;

        if ($token === '' || empty($account['id'])) {
            throw new SocialPlatformException('Instagram: respons token tidak lengkap');
        }

        return [
            'account_id' => (string) $account['id'],
            'username' => isset($account['username']) ? (string) $account['username'] : null,
            'access_token' => $token,
            'refresh_token' => null,
            'expires_in' => empty($data['expires_in']) ? null : (int) $data['expires_in'],
            'refresh_expires_in' => null,
            'scopes' => self::SCOPES,
        ];
    }

    /**
     * shortcut: SUAT dibuat "tidak pernah kedaluwarsa" di konfigurasi, jadi tidak ada yang diperbarui; bila konfigurasi
     * diganti ke token berbatas waktu, bangun pembaruan lewat System User Access Token Management API.
     */
    public function refresh(string $accessToken, ?string $refreshToken): array
    {
        return ['access_token' => $accessToken, 'refresh_token' => null, 'expires_in' => null, 'refresh_expires_in' => null];
    }

    public function refreshBeforeHours(): int
    {
        return 24 * 10;
    }

    public function accountMetrics(string $accessToken, string $accountId, CarbonImmutable $day): array
    {
        $range = ['period' => 'day', 'metric_type' => 'total_value', 'since' => $day->startOfDay()->timestamp, 'until' => $day->addDay()->startOfDay()->timestamp, 'access_token' => $accessToken];
        $out = [];

        $account = $this->json(fn () => Http::get($this->graph($accountId), ['fields' => 'followers_count', 'access_token' => $accessToken]));
        if (isset($account['followers_count'])) {
            $out['followers_total'] = (int) $account['followers_count'];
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
        return 'https://graph.facebook.com/'.config('services.instagram.graph_version').'/'.$path;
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
