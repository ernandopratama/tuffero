<?php

namespace App\Services\Social;

use App\Models\AuditLog;
use App\Models\MarketingDraft;
use App\Models\MarketingDraftMetric;
use App\Models\SocialAccountMetric;
use App\Models\SocialConnection;
use App\Models\SocialVideoMetric;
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
     * @return array<string, string> hasil per platform: `saved` atau `skipped` (sudah ada catatan) untuk angka akun, ditambah
     *                               ringkasan video untuk TikTok, atau pesan galat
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

        $result = $this->syncAccount($connection, $client, $day);
        if ($client instanceof TikTokClient) {
            $result .= '; '.$this->syncTikTokVideos($connection, $client);
        }

        return $result;
    }

    private function syncAccount(SocialConnection $connection, SocialPlatformClient $client, CarbonImmutable $day): string
    {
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

    /** Video yang diunggah dalam rentang ini terus diperbarui angkanya (hari). */
    public const VIDEO_DAYS = 90;

    /**
     * Angka per video TikTok untuk Performa Konten (D-248): video dicocokkan ke draf lewat ID video di tautan posting
     * yang sudah dicatat tim (`/video/{id}`). Satu catatan per draf per hari (tanggal baca, WIB), `source` = `api`,
     * `saves` kosong. Catatan hari itu yang sudah ada (manual atau API) tidak ditimpa.
     *
     * shortcut: tautan pendek vm.tiktok.com / vt.tiktok.com tidak memuat ID video, jadi tidak cocok; tim perlu memakai
     * tautan lengkap sampai pengalihan tautan pendek dibuat.
     */
    private function syncTikTokVideos(SocialConnection $connection, TikTokClient $client): string
    {
        $drafts = $this->tiktokDraftLinks();
        $today = now('Asia/Jakarta')->toDateString();
        $videos = $client->videos($connection->access_token, CarbonImmutable::now('Asia/Jakarta')->subDays(self::VIDEO_DAYS));

        // Semua video akun, termasuk yang tanpa draf (D-254); sinkron ulang di hari yang sama memperbarui angkanya.
        if ($videos !== []) {
            SocialVideoMetric::upsert(array_map(fn (array $video) => [
                'platform' => 'tiktok', 'video_id' => $video['id'], 'title' => $video['title'], 'share_url' => $video['share_url'],
                'posted_at' => $video['posted_at'], 'measured_on' => $today, 'views' => $video['views'], 'likes' => $video['likes'],
                'comments' => $video['comments'], 'shares' => $video['shares'], 'created_at' => now(), 'updated_at' => now(),
            ], $videos), ['platform', 'video_id', 'measured_on'], ['title', 'share_url', 'posted_at', 'views', 'likes', 'comments', 'shares', 'updated_at']);
        }

        $saved = $unmatched = 0;
        foreach ($videos as $video) {
            if (! isset($drafts[$video['id']])) {
                $unmatched++;

                continue;
            }
            foreach ($drafts[$video['id']] as $draftId => $postUrl) {
                $exists = MarketingDraftMetric::query()->where(['marketing_draft_id' => $draftId, 'platform' => 'tiktok', 'measured_on' => $today])->exists();
                if ($exists) {
                    continue;
                }
                DB::transaction(function () use ($draftId, $postUrl, $today, $video) {
                    $metric = new MarketingDraftMetric(['platform' => 'tiktok', 'post_url' => $postUrl, 'measured_on' => $today, 'views' => $video['views'], 'likes' => $video['likes'], 'comments' => $video['comments'], 'shares' => $video['shares'], 'saves' => null]);
                    $metric->forceFill(['marketing_draft_id' => $draftId, 'source' => MarketingDraftMetric::API])->save();
                    AuditLog::record('marketing_draft.metric_imported', $metric->draft, ['metric_id' => $metric->id, 'platform' => 'tiktok', 'measured_on' => $today]);
                });
                $saved++;
            }
        }

        return "video: {$saved} dicatat, {$unmatched} tanpa draf";
    }

    /**
     * Semua video TikTok akun yang diposting dalam `$days` hari (D-254): angka hari baca terakhir, selisih views dari baca
     * sebelumnya, dan draf yang cocok (kosong = tanpa draf). Urut views terbanyak.
     *
     * @return array{measured_on: ?string, totals: array{videos: int, with_draft: int, views: int}, items: list<array<string, mixed>>}
     */
    public function tiktokVideoOverview(int $days): array
    {
        $latest = SocialVideoMetric::query()->where('platform', 'tiktok')->max('measured_on');
        if ($latest === null) {
            return ['measured_on' => null, 'totals' => ['videos' => 0, 'with_draft' => 0, 'views' => 0], 'items' => []];
        }

        $rows = SocialVideoMetric::query()->where(['platform' => 'tiktok', 'measured_on' => $latest])
            ->where('posted_at', '>=', now()->subDays($days))->orderByDesc('views')->get();
        $previous = SocialVideoMetric::query()->where('platform', 'tiktok')->where('measured_on', '<', $latest)
            ->whereIn('video_id', $rows->pluck('video_id'))->orderBy('measured_on')->pluck('views', 'video_id');
        $links = $this->tiktokDraftLinks();
        $drafts = MarketingDraft::query()->whereIn('id', collect($links)->flatMap(fn (array $byDraft) => array_keys($byDraft))->unique())
            ->get(['id', 'public_id', 'number', 'title'])->keyBy('id');

        $items = $rows->map(function (SocialVideoMetric $row) use ($previous, $links, $drafts) {
            $draft = $drafts->get(array_key_first($links[$row->video_id] ?? []) ?? 0);

            return [
                'video_id' => $row->video_id,
                'title' => $row->title,
                'share_url' => $row->share_url,
                'posted_at' => $row->posted_at?->toIso8601String(),
                'views' => $row->views,
                'likes' => $row->likes,
                'comments' => $row->comments,
                'shares' => $row->shares,
                'views_change' => $previous->has($row->video_id) ? $row->views - (int) $previous[$row->video_id] : null,
                'draft' => $draft ? ['id' => $draft->public_id, 'number' => $draft->number, 'title' => $draft->title] : null,
            ];
        })->values()->all();

        return [
            'measured_on' => (string) $latest,
            'totals' => ['videos' => count($items), 'with_draft' => count(array_filter($items, fn ($i) => $i['draft'] !== null)), 'views' => array_sum(array_column($items, 'views'))],
            'items' => $items,
        ];
    }

    /**
     * ID video TikTok -> [draf => tautan] untuk draf yang sudah diposting (lihat shortcut tautan pendek di atas).
     *
     * @return array<string, array<int, string>>
     */
    public function tiktokDraftLinks(): array
    {
        $drafts = [];
        // Tautan yang diisi saat draf ditandai diposting, lalu tautan di catatan manual.
        MarketingDraft::query()->where('status', MarketingDraft::POSTED)->whereNotNull('post_url')->get(['id', 'post_url'])
            ->each(function (MarketingDraft $draft) use (&$drafts) {
                if (str_contains((string) $draft->post_url, 'tiktok.com') && preg_match('~/video/(\d+)~', (string) $draft->post_url, $m)) {
                    $drafts[$m[1]][$draft->id] = $draft->post_url;
                }
            });
        MarketingDraftMetric::query()->where('platform', 'tiktok')
            ->whereHas('draft', fn ($q) => $q->where('status', MarketingDraft::POSTED))
            ->orderBy('measured_on')->get(['marketing_draft_id', 'post_url'])
            ->each(function (MarketingDraftMetric $metric) use (&$drafts) {
                if (preg_match('~/video/(\d+)~', $metric->post_url, $m)) {
                    $drafts[$m[1]][$metric->marketing_draft_id] = $metric->post_url;
                }
            });

        return $drafts;
    }
}
