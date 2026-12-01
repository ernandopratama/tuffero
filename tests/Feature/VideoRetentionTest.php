<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MarketingDraft;
use App\Models\MarketingVideoJob;
use App\Models\StudioVideo;
use App\Models\User;
use App\Services\MarketingDraftService;
use App\Services\VideoRetentionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * D-170: rollback ke preview versi sebelumnya dan kembali ke versi terakhir, pekerja menerima versi dasarnya, dan masa simpan
 * berkas video (2 preview terakhir, final 60 hari, bahan Studio 7 hari setelah final dengan pemberitahuan H-2), semuanya tercatat.
 */
class VideoRetentionTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/v1/admin/marketing-drafts';

    private const STUDIO = '/api/v1/admin/studio-videos';

    private const WORKER = '/api/v1/integrations/video-worker/jobs';

    private const TOKEN = 'token-pekerja-video-uji-yang-panjangnya-lebih-dari-32';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['services.video_worker.token' => self::TOKEN]);
        Storage::fake('local');
        Queue::fake();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function worker(): array
    {
        return ['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json'];
    }

    private function mp4(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('v.mp4', "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2mp41".str_repeat("\x00", 64))->mimeType('video/mp4');
    }

    private function draft(): MarketingDraft
    {
        $draft = app(MarketingDraftService::class)->create(['type' => 'video_script', 'title' => 'Macaron', 'body' => 'Hook', 'video_tool' => 'lemo', 'video_style' => 'tuffero-kabar-dapur'], null);
        $draft->forceFill(['status' => MarketingDraft::APPROVED, 'storyboard' => ['hook' => 'H', 'scenes' => [], 'caption' => 'C'], 'storyboard_status' => MarketingDraft::STORYBOARD_READY])->save();

        return $draft->refresh();
    }

    /** Pekerja mengambil pekerjaan berikutnya dan mengunggah preview; mengembalikan data pekerjaan. */
    private function previewNext(): array
    {
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk()->json('data');
        $this->post(self::WORKER."/{$job['id']}/preview", ['video' => $this->mp4()], $this->worker())->assertOk();

        return $job;
    }

    /** Draf dengan N versi preview (v1 awal, sisanya revisi), state review. */
    private function draftWithPreviews(User $marketing, int $count): array
    {
        $draft = $this->draft();
        $url = self::ADMIN."/{$draft->public_id}/video";
        $this->actingAs($marketing)->postJson("{$url}/start")->assertCreated();
        $this->previewNext();
        for ($i = 2; $i <= $count; $i++) {
            $this->actingAs($marketing)->postJson("{$url}/revise", ['prompt' => "Revisi ke-{$i}"])->assertCreated();
            $this->previewNext();
        }

        return [$draft, $url];
    }

    public function test_rollback_to_previous_version_drives_revision_and_final_and_can_return_to_latest(): void
    {
        $marketing = $this->staff('marketing');
        [$draft, $url] = $this->draftWithPreviews($marketing, 2);

        // Hanya versi lama yang preview-nya ada; versi yang tidak ada ditolak. Viewer tanpa izin kelola tidak boleh.
        $this->actingAs($marketing)->postJson("{$url}/base", ['version' => 9])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->actingAs($this->staff('store-admin'))->postJson("{$url}/base", ['version' => 1])->assertForbidden();

        $this->actingAs($marketing)->postJson("{$url}/base", ['version' => 1])->assertOk()->assertJsonPath('data.video.base_version', 1)->assertJsonPath('data.video.state', 'review');
        $this->assertTrue(AuditLog::where('action', 'marketing_draft.video_base_selected')->where('changes->version', 1)->exists());
        // Kembali ke versi terakhir.
        $this->actingAs($marketing)->postJson("{$url}/base", ['version' => null])->assertOk()->assertJsonPath('data.video.base_version', null);

        // Revisi dari versi 1: pekerja menerima base_version 1, pilihan di draf kembali kosong.
        $this->actingAs($marketing)->postJson("{$url}/base", ['version' => 1])->assertOk();
        $this->actingAs($marketing)->postJson("{$url}/revise", ['prompt' => 'Dari versi 1 saja.'])->assertCreated()->assertJsonPath('data.video.base_version', null);
        $third = $this->previewNext();
        $this->assertSame(3, $third['version']);
        $this->assertSame(1, $third['base_version']);

        // Setujui versi 2 lewat rollback: final dirender dari versi 2.
        $this->actingAs($marketing)->postJson("{$url}/base", ['version' => 2])->assertOk();
        $this->actingAs($marketing)->postJson("{$url}/approve")->assertOk()->assertJsonPath('data.video.state', 'finalizing');
        $final = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertJsonPath('data.kind', 'final')->json('data');
        $this->assertSame(2, $final['base_version']);
        $this->assertTrue(AuditLog::where('action', 'marketing_draft.video_approved')->where('changes->approved_version', 2)->exists());

        // Final dibatalkan: tinjauan kembali dengan pilihan versi 2.
        $this->actingAs($marketing)->postJson("{$url}/jobs/{$final['id']}/cancel")->assertOk()->assertJsonPath('data.video.state', 'review')->assertJsonPath('data.video.base_version', 2);
    }

    public function test_prune_keeps_two_latest_previews_plus_the_selected_version(): void
    {
        $marketing = $this->staff('marketing');
        [$draft, $url] = $this->draftWithPreviews($marketing, 4);
        $this->actingAs($marketing)->postJson("{$url}/base", ['version' => 1])->assertOk();
        $paths = MarketingVideoJob::where('marketing_draft_id', $draft->id)->orderBy('version')->pluck('preview_path', 'version');

        $this->assertSame(1, app(VideoRetentionService::class)->prune()['previews']);

        $left = MarketingVideoJob::where('marketing_draft_id', $draft->id)->orderBy('version')->pluck('preview_path', 'version');
        $this->assertNull($left[2]);
        $this->assertNotNull($left[1]);
        $this->assertNotNull($left[3]);
        $this->assertNotNull($left[4]);
        Storage::disk('local')->assertMissing($paths[2]);
        Storage::disk('local')->assertExists($paths[1]);
        $this->assertTrue(AuditLog::where('action', 'marketing_draft.video_previews_pruned')->exists());
        // Versi yang sudah dihapus tidak bisa dipilih lagi.
        $this->actingAs($marketing)->postJson("{$url}/base", ['version' => 2])->assertUnprocessable();
    }

    public function test_final_is_deleted_permanently_after_60_days_with_an_audit_entry(): void
    {
        $marketing = $this->staff('marketing');
        [$draft, $url] = $this->draftWithPreviews($marketing, 1);
        $this->actingAs($marketing)->postJson("{$url}/approve")->assertOk();
        $final = $this->postJson(self::WORKER.'/claim', [], $this->worker())->json('data.id');
        $this->post(self::WORKER."/{$final}/final", ['video' => $this->mp4(), 'cover' => UploadedFile::fake()->image('c.jpg', 1080, 1920)], $this->worker())->assertOk();
        $draft->refresh();
        $files = [$draft->final_video_path, $draft->final_cover_path];
        $this->actingAs($marketing)->getJson(self::ADMIN)->assertJsonPath('data.items.0.video.final.delete_at', $draft->final_uploaded_at->copy()->addDays(60)->toJSON());

        $this->travel(59)->days();
        $this->assertSame(0, app(VideoRetentionService::class)->prune()['finals']);
        Storage::disk('local')->assertExists($files[0]);

        $this->travel(2)->days();
        $this->assertSame(1, app(VideoRetentionService::class)->prune()['finals']);
        foreach ($files as $file) {
            Storage::disk('local')->assertMissing($file);
        }
        $this->assertSame(0, MarketingVideoJob::where('marketing_draft_id', $draft->id)->whereNotNull('preview_path')->count());
        $video = $this->actingAs($marketing)->getJson(self::ADMIN)->json('data.items.0.video');
        $this->assertSame('final_deleted', $video['state']);
        $this->assertNull($video['final']);
        $this->assertNotNull($video['final_deleted_at']);
        $this->assertTrue(AuditLog::where('action', 'marketing_draft.video_final_expired')->exists());
        $this->actingAs($marketing)->get("{$url}/final/video")->assertNotFound();
        $this->actingAs($marketing)->postJson("{$url}/start")->assertUnprocessable();
    }

    public function test_studio_assets_get_a_notice_then_are_deleted_seven_days_after_the_final(): void
    {
        $owner = $this->staff('owner');
        $form = ['title' => 'Roket', 'prompt' => 'Jelaskan cara kerja roket.', 'video_tool' => 'lemo', 'video_style' => 'caption-news', 'narration' => false, 'platform' => 'tiktok'];
        $id = $this->actingAs($owner)->postJson(self::STUDIO, $form)->assertCreated()->json('data.item.id');
        $this->actingAs($owner)->postJson(self::STUDIO."/{$id}/assets", ['file' => UploadedFile::fake()->createWithContent('catatan.txt', 'halo')])->assertCreated();
        // Video bahan maksimal 50 MB.
        $big = UploadedFile::fake()->createWithContent('besar.mp4', "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2mp41".str_repeat("\x00", 51 * 1024 * 1024));
        $this->actingAs($owner)->postJson(self::STUDIO."/{$id}/assets", ['file' => $big])->assertUnprocessable()->assertJsonValidationErrors('file');

        $studio = StudioVideo::where('public_id', $id)->firstOrFail();
        $studio->forceFill(['final_video_path' => 'x/final.mp4', 'final_uploaded_at' => now()])->save();
        $path = $studio->assets()->value('path');
        $this->actingAs($owner)->getJson(self::STUDIO."/{$id}")->assertJsonPath('data.item.assets_delete_at', $studio->final_uploaded_at->copy()->addDays(7)->toJSON());

        $this->travel(4)->days();
        $this->assertSame(['notices' => 0, 'assets' => 0], array_intersect_key(app(VideoRetentionService::class)->prune(), ['notices' => 1, 'assets' => 1]));

        $this->travel(2)->days(); // hari ke-6: pemberitahuan
        $this->assertSame(1, app(VideoRetentionService::class)->prune()['notices']);
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $owner->id)->exists());
        $this->assertSame(0, app(VideoRetentionService::class)->prune()['notices']);

        $this->travel(1)->days(); // hari ke-7: pemberitahuan belum berumur 2 hari, bahan belum dihapus
        $this->assertSame(0, app(VideoRetentionService::class)->prune()['assets']);
        Storage::disk('local')->assertExists($path);

        $this->travel(1)->days();
        $this->assertSame(1, app(VideoRetentionService::class)->prune()['assets']);
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, $studio->assets()->count());
        $this->assertTrue(AuditLog::where('action', 'studio_video.assets_expired')->exists());
    }

    public function test_draft_revision_attachments_are_deleted_seven_days_after_the_final(): void
    {
        $marketing = $this->staff('marketing');
        $draft = app(MarketingDraftService::class)->create(['type' => 'video_script', 'title' => 'Brownis', 'body' => 'Isi'], null);
        $draft->forceFill(['status' => MarketingDraft::APPROVED])->save();
        $this->actingAs($marketing)->postJson(self::ADMIN."/{$draft->public_id}/video/assets", ['file' => UploadedFile::fake()->createWithContent('catatan.txt', 'halo')])->assertCreated();
        $draft->forceFill(['final_video_path' => 'x/final.mp4', 'final_uploaded_at' => now()])->save();
        $path = $draft->assets()->value('path');

        $this->travel(6)->days();
        $this->assertSame(1, app(VideoRetentionService::class)->prune()['notices']);
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $marketing->id)->exists());
        $this->travel(2)->days();
        $this->assertSame(1, app(VideoRetentionService::class)->prune()['assets']);
        Storage::disk('local')->assertMissing($path);
        $this->assertTrue(AuditLog::where('action', 'marketing_draft.assets_expired')->exists());
    }
}
