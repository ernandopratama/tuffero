<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MarketingDraft;
use App\Models\MarketingDraftMetric;
use App\Models\SocialAccountMetric;
use App\Models\SocialConnection;
use App\Models\SocialVideoMetric;
use App\Models\User;
use App\Services\MarketingDraftService;
use App\Services\MarketingMetricService;
use App\Services\Social\SocialConnectionService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Koneksi API resmi Instagram dan TikTok (OQ-31, D-216): izin, state OAuth, token terenkripsi, sinkron harian. */
class SocialConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/social-connections';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Queue::fake();
        Http::preventStrayRequests();
        config([
            'services.instagram' => ['client_id' => 'meta-app', 'client_secret' => 'meta-secret', 'config_id' => 'cfg-1', 'redirect' => null, 'graph_version' => 'v27.0'],
            'services.tiktok' => ['client_key' => 'tt-app', 'client_secret' => 'tt-secret', 'redirect' => null],
        ]);
    }

    private function staff(string $role = 'super-admin'): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function fakeInstagram(): void
    {
        Http::fake([
            'graph.facebook.com/v27.0/oauth/access_token*' => Http::response(['access_token' => 'long-token-rahasia', 'token_type' => 'bearer']),
            'graph.facebook.com/v27.0/me/assigned_instagram_accounts*' => Http::response(['data' => [['id' => '17841', 'username' => 'tuffero']]]),
            'graph.facebook.com/v27.0/17841/insights*' => function ($request) {
                return str_contains($request->url(), 'follows_and_unfollows')
                    ? Http::response(['data' => [['name' => 'follows_and_unfollows', 'total_value' => ['breakdowns' => [['results' => [['dimension_values' => ['FOLLOWER'], 'value' => 30], ['dimension_values' => ['NON_FOLLOWER'], 'value' => 4]]]]]]]])
                    : Http::response(['data' => [
                        ['name' => 'views', 'total_value' => ['value' => 5000]],
                        ['name' => 'reach', 'total_value' => ['value' => 3200]],
                        ['name' => 'accounts_engaged', 'total_value' => ['value' => 210]],
                        ['name' => 'total_interactions', 'total_value' => ['value' => 480]],
                    ]]);
            },
            'graph.facebook.com/v27.0/17841*' => Http::response(['id' => '17841', 'followers_count' => 44400]),
        ]);
    }

    private function connectInstagram(User $user): void
    {
        $redirect = $this->actingAs($user)->get(self::URL.'/instagram/connect')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://www.facebook.com/dialog/oauth?', $redirect);
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);

        $this->actingAs($user)->get(self::URL.'/instagram/callback?code=abc&state='.$query['state'])->assertRedirect('/admin/performa-akun?sosial=terhubung&platform=instagram');
    }

    public function test_only_super_admin_with_mfa_can_manage_connections(): void
    {
        $this->actingAs($this->staff('marketing'))->getJson(self::URL)->assertForbidden();
        $this->actingAs($this->staff('marketing'))->get(self::URL.'/instagram/connect')->assertForbidden();

        $noMfa = User::factory()->create(['mfa_totp_confirmed_at' => null]);
        $noMfa->assignRole('super-admin');
        $this->actingAs($noMfa)->getJson(self::URL)->assertForbidden();

        $this->actingAs($this->staff())->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.instagram.configured', true)
            ->assertJsonPath('data.instagram.connected', false)
            ->assertJsonPath('data.tiktok.connected', false);
    }

    public function test_unconfigured_platform_does_not_leave_the_site(): void
    {
        config(['services.tiktok.client_key' => null]);

        $this->actingAs($this->staff())->get(self::URL.'/tiktok/connect')->assertRedirect('/admin/performa-akun?sosial=belum-diatur&platform=tiktok');
        $this->actingAs($this->staff())->getJson(self::URL)->assertJsonPath('data.tiktok.configured', false);
        $this->actingAs($this->staff())->get(self::URL.'/facebook/connect')->assertNotFound();
    }

    public function test_callback_rejects_wrong_missing_or_reused_state(): void
    {
        $user = $this->staff();

        // Tanpa state di sesi (kode disisipkan dari luar).
        $this->actingAs($user)->get(self::URL.'/instagram/callback?code=abc&state=x')->assertRedirect('/admin/performa-akun?sosial=gagal&platform=instagram');

        $redirect = $this->actingAs($user)->get(self::URL.'/instagram/connect')->headers->get('Location');
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        $this->actingAs($user)->get(self::URL.'/instagram/callback?code=abc&state=salah')->assertRedirect('/admin/performa-akun?sosial=gagal&platform=instagram');
        // State sudah terpakai oleh percobaan di atas.
        $this->actingAs($user)->get(self::URL.'/instagram/callback?code=abc&state='.$query['state'])->assertRedirect('/admin/performa-akun?sosial=gagal&platform=instagram');

        $this->assertSame(0, SocialConnection::count());
        Http::assertNothingSent();
    }

    public function test_connect_stores_encrypted_long_lived_token_and_never_returns_it(): void
    {
        $this->fakeInstagram();
        $user = $this->staff();

        $this->connectInstagram($user);

        $connection = SocialConnection::firstOrFail();
        $this->assertSame('long-token-rahasia', $connection->access_token);
        $this->assertSame('tuffero', $connection->username);
        $this->assertNull($connection->token_expires_at); // SUAT "tidak pernah kedaluwarsa"
        $raw = DB::table('social_connections')->value('access_token');
        $this->assertStringNotContainsString('long-token-rahasia', $raw);
        $this->assertTrue(AuditLog::where('action', 'social_connection.connected')->where('actor_user_id', $user->id)->exists());

        $json = $this->actingAs($user)->getJson(self::URL)->assertOk()->assertJsonPath('data.instagram.connected', true)->assertJsonPath('data.instagram.username', 'tuffero')->getContent();
        $this->assertStringNotContainsString('token-rahasia', $json);
    }

    public function test_daily_sync_records_api_numbers_and_keeps_manual_records(): void
    {
        $this->fakeInstagram();
        $this->connectInstagram($this->staff());
        $day = CarbonImmutable::parse('2026-12-11', 'Asia/Jakarta');

        $this->assertSame(['instagram' => 'saved'], app(SocialConnectionService::class)->syncAll($day));
        $metric = SocialAccountMetric::firstOrFail();
        $this->assertSame(['api', 1, '2026-12-11', 44400, 5000, 3200, 210, 480, 30, 4, null, null], [
            $metric->source, $metric->period_days, $metric->period_end, $metric->followers_total, $metric->views, $metric->accounts_reached,
            $metric->accounts_engaged, $metric->interactions, $metric->followers_gained, $metric->followers_lost, $metric->link_taps, $metric->profile_visits,
        ]);

        // Hari yang sudah punya catatan (manual atau sinkron sebelumnya) tidak ditimpa.
        $this->assertSame(['instagram' => 'skipped'], app(SocialConnectionService::class)->syncAll($day));
        $this->assertSame(1, SocialAccountMetric::count());
        $this->assertNotNull(SocialConnection::first()->last_synced_at);
    }

    public function test_rejected_token_marks_connection_expired_and_disconnect_removes_it(): void
    {
        $user = $this->staff();
        $connection = SocialConnection::create(['platform' => 'tiktok', 'account_id' => 'open-1', 'access_token' => 'old', 'refresh_token' => 'refresh-1', 'token_expires_at' => now()->subHour(), 'status' => 'active']);
        Http::fake(['open.tiktokapis.com/v2/oauth/token/' => Http::response(['error' => 'invalid_grant', 'error_description' => 'x'], 200)]);

        $result = app(SocialConnectionService::class)->syncAll(CarbonImmutable::now('Asia/Jakarta')->subDay());

        $this->assertSame('expired', $connection->fresh()->status);
        $this->assertStringContainsString('invalid_grant', $result['tiktok']);
        $this->assertSame(0, SocialAccountMetric::count());

        $this->actingAs($user)->deleteJson(self::URL.'/tiktok')->assertOk();
        $this->assertSame(0, SocialConnection::count());
        $this->assertTrue(AuditLog::where('action', 'social_connection.disconnected')->exists());
    }

    public function test_tiktok_sync_refreshes_short_token_and_records_followers(): void
    {
        SocialConnection::create(['platform' => 'tiktok', 'account_id' => 'open-1', 'access_token' => 'old', 'refresh_token' => 'refresh-1', 'token_expires_at' => now()->addHours(2), 'status' => 'active']);
        Http::fake([
            'open.tiktokapis.com/v2/oauth/token/' => Http::response(['access_token' => 'new', 'refresh_token' => 'refresh-2', 'expires_in' => 86400, 'refresh_expires_in' => 31536000, 'open_id' => 'open-1']),
            'open.tiktokapis.com/v2/user/info/*' => Http::response(['data' => ['user' => ['open_id' => 'open-1', 'follower_count' => 258100, 'likes_count' => 900000]], 'error' => ['code' => 'ok']]),
            'open.tiktokapis.com/v2/video/list/*' => Http::response(['data' => ['videos' => [], 'has_more' => false], 'error' => ['code' => 'ok']]),
        ]);

        app(SocialConnectionService::class)->syncAll(CarbonImmutable::parse('2026-12-11', 'Asia/Jakarta'));

        $connection = SocialConnection::firstOrFail();
        $this->assertSame(['new', 'refresh-2'], [$connection->access_token, $connection->refresh_token]);
        $metric = SocialAccountMetric::firstOrFail();
        $this->assertSame([258100, 900000, null], [$metric->followers_total, $metric->account_likes_total, $metric->views]);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'user/info') && $request->hasHeader('Authorization', 'Bearer new'));
    }

    public function test_all_tiktok_videos_are_stored_and_listed_with_their_draft_badge(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-21 06:00', 'Asia/Jakarta'));
        $draft = app(MarketingDraftService::class)->create(['type' => 'video_script', 'title' => 'Pia', 'body' => 'x'], null, MarketingDraft::MANUAL);
        $draft->forceFill(['status' => MarketingDraft::POSTED, 'post_url' => 'https://www.tiktok.com/@tuffero/video/7999'])->save();
        SocialConnection::create(['platform' => 'tiktok', 'account_id' => 'open-1', 'access_token' => 'tok', 'refresh_token' => 'r', 'token_expires_at' => now()->addDays(2), 'status' => 'active']);
        $views = 50;
        Http::fake([
            'open.tiktokapis.com/v2/oauth/token/' => Http::response(['access_token' => 'tok', 'refresh_token' => 'r', 'expires_in' => 86400, 'refresh_expires_in' => 31536000, 'open_id' => 'open-1']),
            'open.tiktokapis.com/v2/user/info/*' => Http::response(['data' => ['user' => ['follower_count' => 258100]], 'error' => ['code' => 'ok']]),
            'open.tiktokapis.com/v2/video/list/*' => function () use (&$views) {
                return Http::response(['data' => ['videos' => [
                    ['id' => '7999', 'create_time' => now()->subDays(3)->timestamp, 'title' => '', 'video_description' => 'Pia kukus hangat', 'share_url' => 'https://www.tiktok.com/@tuffero/video/7999', 'view_count' => $views, 'like_count' => 1, 'comment_count' => 0, 'share_count' => 0],
                    ['id' => '8000', 'create_time' => now()->subDays(20)->timestamp, 'title' => 'Nastar', 'share_url' => 'https://www.tiktok.com/@tuffero/video/8000', 'view_count' => 900, 'like_count' => 30, 'comment_count' => 2, 'share_count' => 4],
                ], 'has_more' => false], 'error' => ['code' => 'ok']]);
            },
        ]);

        app(SocialConnectionService::class)->syncAll(CarbonImmutable::parse('2026-12-20', 'Asia/Jakarta'));
        app(SocialConnectionService::class)->syncAll(CarbonImmutable::parse('2026-12-20', 'Asia/Jakarta'));
        $this->assertSame(2, SocialVideoMetric::count(), 'sinkron ulang di hari yang sama tidak menggandakan');

        $this->travelTo(CarbonImmutable::parse('2026-12-22 06:00', 'Asia/Jakarta'));
        $views = 80;
        app(SocialConnectionService::class)->syncAll(CarbonImmutable::parse('2026-12-21', 'Asia/Jakarta'));

        $this->actingAs($this->staff('marketing'))->getJson('/api/v1/admin/social-videos?days=30')->assertOk()
            ->assertJsonPath('data.measured_on', '2026-12-22')
            ->assertJsonPath('data.totals', ['videos' => 2, 'with_draft' => 1, 'views' => 980])
            ->assertJsonPath('data.items.0.video_id', '8000')
            ->assertJsonPath('data.items.0.draft', null)
            ->assertJsonPath('data.items.1.title', 'Pia kukus hangat')
            ->assertJsonPath('data.items.1.views_change', 30)
            ->assertJsonPath('data.items.1.draft.id', $draft->public_id);
        $this->actingAs($this->staff('marketing'))->getJson('/api/v1/admin/social-videos?days=7')->assertOk()->assertJsonPath('data.totals.videos', 1);
        $this->actingAs($this->staff('admin-akc'))->getJson('/api/v1/admin/social-videos')->assertForbidden();

        // Ringkasan Performa Konten: angka, peringkat, dan tren TikTok dari semua video.
        $overview = $this->actingAs($this->staff('marketing'))->getJson('/api/v1/admin/marketing-metrics/overview?days=30')->assertOk();
        $overview->assertJsonPath('data.tiktok_source', 'videos')
            ->assertJsonPath('data.platforms.tiktok.contents', 2)
            ->assertJsonPath('data.totals.views', 980)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.draft_id', null)
            ->assertJsonPath('data.items.0.spark', [900, 900])
            ->assertJsonPath('data.items.1.draft_id', $draft->public_id)
            ->assertJsonPath('data.items.1.number', $draft->number)
            ->assertJsonPath('data.items.1.views_change', 30);
        // Tren: kosong sebelum baca API pertama, lalu jumlah semua video per hari; titik terakhir sama dengan total.
        $this->assertSame([null, 950, 980], array_column(array_slice($overview->json('data.trend'), -3), 'tiktok'));

        // Hari tanpa sinkron membawa angka terakhir; filter Instagram tidak memuat video TikTok.
        $this->travelTo(CarbonImmutable::parse('2026-12-23 05:00', 'Asia/Jakarta'));
        $overview = $this->getJson('/api/v1/admin/marketing-metrics/overview?days=30')->assertOk();
        $this->assertSame([950, 980, 980], array_column(array_slice($overview->json('data.trend'), -3), 'tiktok'));
        $this->getJson('/api/v1/admin/marketing-metrics/overview?days=30&platform=instagram')->assertOk()
            ->assertJsonPath('data.tiktok_source', 'drafts')->assertJsonCount(0, 'data.items');
    }

    public function test_tiktok_videos_fill_content_metrics_for_matching_drafts_only(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-21 06:00', 'Asia/Jakarta'));
        $user = $this->staff();
        $draft = app(MarketingDraftService::class)->create(['type' => 'video_script', 'title' => 'Nastar', 'body' => 'x'], null, MarketingDraft::MANUAL);
        $draft->forceFill(['status' => MarketingDraft::POSTED])->save();
        // Draf kedua hanya punya tautan dari "Tandai diposting" (D-248), tanpa catatan manual.
        $linked = app(MarketingDraftService::class)->create(['type' => 'video_script', 'title' => 'Pia', 'body' => 'x'], null, MarketingDraft::MANUAL);
        $linked->forceFill(['status' => MarketingDraft::POSTED, 'post_url' => 'https://www.tiktok.com/@tuffero/video/7999'])->save();
        $manual = new MarketingDraftMetric(['platform' => 'tiktok', 'post_url' => 'https://www.tiktok.com/@tuffero/video/7123?lang=id', 'measured_on' => '2026-12-19', 'views' => 100, 'likes' => 5, 'shares' => 1, 'comments' => 1, 'saves' => 2]);
        $manual->marketing_draft_id = $draft->id;
        $manual->save();

        SocialConnection::create(['platform' => 'tiktok', 'account_id' => 'open-1', 'access_token' => 'tok', 'refresh_token' => 'r', 'token_expires_at' => now()->addDays(2), 'status' => 'active']);
        $recent = now()->subDays(3)->timestamp;
        Http::fake([
            'open.tiktokapis.com/v2/user/info/*' => Http::response(['data' => ['user' => ['follower_count' => 258100]], 'error' => ['code' => 'ok']]),
            'open.tiktokapis.com/v2/video/list/*' => Http::response(['data' => ['videos' => [
                ['id' => '7123', 'create_time' => $recent, 'view_count' => 1500, 'like_count' => 80, 'comment_count' => 6, 'share_count' => 9],
                ['id' => '7999', 'create_time' => $recent, 'view_count' => 50, 'like_count' => 1, 'comment_count' => 0, 'share_count' => 0],
                ['id' => '1000', 'create_time' => now()->subDays(200)->timestamp, 'view_count' => 1, 'like_count' => 0, 'comment_count' => 0, 'share_count' => 0],
            ], 'has_more' => true, 'cursor' => 5], 'error' => ['code' => 'ok']]),
        ]);

        $result = app(SocialConnectionService::class)->syncAll(CarbonImmutable::parse('2026-12-20', 'Asia/Jakarta'));

        $this->assertSame('saved; video: 2 dicatat, 0 tanpa draf', $result['tiktok']);
        $this->assertSame(50, MarketingDraftMetric::where('marketing_draft_id', $linked->id)->value('views'));
        $api = MarketingDraftMetric::where('source', 'api')->where('marketing_draft_id', $draft->id)->firstOrFail();
        $this->assertSame([$draft->id, '2026-12-21', 1500, 80, 6, 9, null, 'https://www.tiktok.com/@tuffero/video/7123?lang=id'], [$api->marketing_draft_id, $api->measured_on, $api->views, $api->likes, $api->comments, $api->shares, $api->saves, $api->post_url]);
        $this->assertTrue(AuditLog::where('action', 'marketing_draft.metric_imported')->exists());
        // Video lama menghentikan halaman; halaman berikutnya tidak diminta.
        Http::assertSentCount(2);

        // Jalan kedua di hari yang sama tidak menggandakan catatan.
        app(SocialConnectionService::class)->syncAll(CarbonImmutable::parse('2026-12-20', 'Asia/Jakarta'));
        $this->assertSame(3, MarketingDraftMetric::count());

        // Dikoreksi tim: menjadi catatan manual dengan angka disimpan.
        app(MarketingMetricService::class)->update($draft, $api, ['views' => 1500, 'likes' => 80, 'shares' => 9, 'comments' => 6, 'saves' => 12], $user);
        $this->assertSame(['manual', 12], [$api->fresh()->source, $api->fresh()->saves]);
    }
}
