<?php

namespace App\Services\Social;

use App\Models\AuditLog;
use App\Models\SocialAccountMetric;
use App\Models\SocialConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Koneksi API resmi Instagram dan TikTok (OQ-31, D-216): menghubungkan akun lewat OAuth, memperbarui token, dan mengisi
 * catatan harian Performa Akun (`social_account_metrics`, `source` = `api`). Catatan manual tim tidak pernah ditimpa.
 */
class SocialConnectionService
{
    public const PLATFORMS = ['instagram', 'tiktok'];

    public function __construct(private InstagramClient $instagram, private TikTokClient $tiktok) {}

    public function client(string $platform): SocialPlatformClient
    {
        return match ($platform) {
            'instagram' => $this->instagram,
            'tiktok' => $this->tiktok,
            default => throw new \InvalidArgumentException("Platform tidak dikenal: {$platform}"),
        };
    }

    public function redirectUri(string $platform): string
    {
        return config("services.{$platform}.redirect") ?: url("/api/v1/admin/social-connections/{$platform}/callback");
    }

    /** Status untuk kartu admin. Tanpa token. @return array<string, array<string, mixed>> */
    public function status(): array
    {
        $connections = SocialConnection::query()->get()->keyBy('platform');

        return collect(self::PLATFORMS)->mapWithKeys(fn (string $platform) => [$platform => [
            'configured' => $this->client($platform)->configured(),
            'connected' => $connections->has($platform),
            ...($connections->has($platform) ? $connections[$platform]->only(['username', 'status', 'last_error', 'token_expires_at', 'last_synced_at', 'created_at']) : []),
        ]])->all();
    }

    /** Membuat state OAuth sekali pakai yang disimpan di sesi admin. */
    public function newState(): string
    {
        return Str::random(40);
    }

    public function connect(string $platform, string $code, User $actor): SocialConnection
    {
        $token = $this->client($platform)->exchangeCode($code, $this->redirectUri($platform));
        if ($token['account_id'] === '') {
            throw new SocialPlatformException(ucfirst($platform).': akun tidak dikenali');
        }

        return DB::transaction(function () use ($platform, $token, $actor) {
            $connection = SocialConnection::query()->updateOrCreate(['platform' => $platform], [
                'account_id' => $token['account_id'],
                'username' => $token['username'],
                'access_token' => $token['access_token'],
                'refresh_token' => $token['refresh_token'],
                'token_expires_at' => $token['expires_in'] ? now()->addSeconds($token['expires_in']) : null,
                'refresh_expires_at' => $token['refresh_expires_in'] ? now()->addSeconds($token['refresh_expires_in']) : null,
                'scopes' => $token['scopes'],
                'status' => SocialConnection::ACTIVE,
                'last_error' => null,
                'connected_by_user_id' => $actor->id,
            ]);
            AuditLog::record('social_connection.connected', $connection, ['platform' => $platform, 'username' => $token['username']], $actor->id);

            return $connection;
        });
    }

    /** Menghapus token dari server. Akses app juga sebaiknya dicabut dari pengaturan akun di platform. */
    public function disconnect(SocialConnection $connection, User $actor): void
    {
        DB::transaction(function () use ($connection, $actor) {
            AuditLog::record('social_connection.disconnected', $connection, ['platform' => $connection->platform, 'username' => $connection->username], $actor->id);
            $connection->delete();
        });
    }

    /**
     * Sinkron harian: perbarui token bila hampir kedaluwarsa, lalu catat angka akun untuk `$day`. Galat satu platform
     * tidak menghentikan platform lain.
     *
     * @return array<string, string> hasil per platform: `saved`, `skipped` (sudah ada catatan), atau pesan galat
     */
    public function syncAll(CarbonImmutable $day): array
    {
        $results = [];
        foreach (SocialConnection::query()->whereIn('status', [SocialConnection::ACTIVE, SocialConnection::ERROR])->get() as $connection) {
            try {
                $results[$connection->platform] = $this->sync($connection, $day);
                $connection->forceFill(['status' => SocialConnection::ACTIVE, 'last_error' => null, 'last_synced_at' => now()])->save();
            } catch (SocialPlatformException $e) {
                $connection->forceFill(['status' => $e->tokenRejected ? SocialConnection::EXPIRED : SocialConnection::ERROR, 'last_error' => Str::limit($e->getMessage(), 250)])->save();
                $results[$connection->platform] = $e->getMessage();
            }
        }

        return $results;
    }

    private function sync(SocialConnection $connection, CarbonImmutable $day): string
    {
        $client = $this->client($connection->platform);
        if ($connection->token_expires_at === null || $connection->token_expires_at->lte(now()->addHours($client->refreshBeforeHours()))) {
            $token = $client->refresh($connection->access_token, $connection->refresh_token);
            $connection->forceFill([
                'access_token' => $token['access_token'],
                'refresh_token' => $token['refresh_token'] ?? $connection->refresh_token,
                'token_expires_at' => $token['expires_in'] ? now()->addSeconds($token['expires_in']) : null,
                'refresh_expires_at' => $token['refresh_expires_in'] ? now()->addSeconds($token['refresh_expires_in']) : $connection->refresh_expires_at,
            ])->save();
        }

        $date = $day->toDateString();
        // Catatan manual (atau sinkron sebelumnya) untuk hari yang sama dibiarkan: data yang diisi tim tidak ditimpa.
        $exists = SocialAccountMetric::query()->real()->where(['platform' => $connection->platform, 'period_days' => 1, 'period_end' => $date])->exists();
        if ($exists) {
            return 'skipped';
        }

        $values = array_intersect_key($client->accountMetrics($connection->access_token, $connection->account_id, $day), array_flip(SocialAccountMetric::fieldsFor($connection->platform)));

        DB::transaction(function () use ($connection, $date, $values) {
            $metric = new SocialAccountMetric(['platform' => $connection->platform, 'period_days' => 1, 'period_end' => $date, 'measured_on' => now('Asia/Jakarta')->toDateString(), 'is_test' => false, ...$values]);
            $metric->forceFill(['source' => 'api'])->save();
            AuditLog::record('social_metric.imported', $metric, ['platform' => $connection->platform, 'period_end' => $date]);
        });

        return 'saved';
    }
}
