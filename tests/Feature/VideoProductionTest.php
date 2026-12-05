<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoCaption;
use App\Models\AuditLog;
use App\Models\MarketingDraft;
use App\Models\MarketingVideoJob;
use App\Models\User;
use App\Services\MarketingDraftService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * D-166: alat dan gaya produksi per draf, antrean produksi video (mulai, revisi lewat prompt, setujui, final), API pekerja
 * dengan token tulis terpisah, preview/unduhan hanya untuk yang boleh melihat draf, dan caption otomatis setelah final.
 */
class VideoProductionTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/v1/admin/marketing-drafts';

    private const WORKER = '/api/v1/integrations/video-worker/jobs';

    private const TOKEN = 'token-pekerja-video-uji-yang-panjangnya-lebih-dari-32';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['services.video_worker.token' => self::TOKEN, 'services.video_editor.token' => 'token-editor-video-uji-yang-panjangnya-lebih-dari-32']);
        Storage::fake('local');
        Queue::fake();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function draft(string $status = MarketingDraft::APPROVED, array $extra = []): MarketingDraft
    {
        $draft = app(MarketingDraftService::class)->create(['type' => 'video_script', 'title' => 'Macaron vs brownis', 'body' => 'Hook: simpan di mana?', ...$extra], null);
        $storyboard = ['hook' => 'Tunggu 20 menit', 'scenes' => [['seconds' => 4, 'visual' => 'Macaron', 'source' => 'foto 1', 'on_screen_text' => 'Teks', 'voice_over' => 'Macaron di kulkas']], 'caption' => 'Saran caption'];
        $draft->forceFill(['status' => $status, 'storyboard' => $storyboard, 'storyboard_status' => MarketingDraft::STORYBOARD_READY])->save();

        return $draft->refresh();
    }

    private function worker(): array
    {
        return ['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json'];
    }

    private function mp4(string $name = 'v.mp4'): UploadedFile
    {
        // kotak ftyp di byte 4–8, seperti MP4 asli
        return UploadedFile::fake()->createWithContent($name, "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2mp41".str_repeat("\x00", 64))->mimeType('video/mp4');
    }

    private function claim(): string
    {
        return $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk()->assertJsonPath('data.workspace', 'tuffero')->json('data.id');
    }

    public function test_tool_and_style_are_validated_and_drive_visual_mode(): void
    {
        $marketing = $this->staff('marketing');
        $base = ['type' => 'video_script', 'title' => 'Video', 'body' => 'Isi'];

        $this->actingAs($marketing)->postJson(self::ADMIN, [...$base, 'video_tool' => 'lemo'])->assertUnprocessable()->assertJsonValidationErrors('video_style');
        $this->actingAs($marketing)->postJson(self::ADMIN, [...$base, 'video_tool' => 'lemo', 'video_style' => 'bukan-gaya'])->assertUnprocessable()->assertJsonValidationErrors('video_style');
        $this->actingAs($marketing)->postJson(self::ADMIN, [...$base, 'video_tool' => 'staff', 'video_style' => 'A'])->assertUnprocessable()->assertJsonValidationErrors('video_style');
        $this->actingAs($marketing)->postJson(self::ADMIN, [...$base, 'video_tool' => 'dalle'])->assertUnprocessable()->assertJsonValidationErrors('video_tool');

        $this->actingAs($marketing)->postJson(self::ADMIN, [...$base, 'video_tool' => 'kit3d', 'video_style' => 'B'])->assertCreated()
            ->assertJsonPath('data.video_tool', 'kit3d')->assertJsonPath('data.video_style', 'B')->assertJsonPath('data.visual_mode', 'team');
        $id = $this->actingAs($marketing)->postJson(self::ADMIN, [...$base, 'video_tool' => 'veo', 'video_style' => ''])->assertCreated()
            ->assertJsonPath('data.visual_mode', 'ai')->assertJsonPath('data.video_style', null)->json('data.id');

        // Berganti alat dari Veo ke rekaman staf mengembalikan mode visual ke tim.
        $this->actingAs($marketing)->patchJson(self::ADMIN."/{$id}", [...$base, 'video_tool' => 'staff'])->assertOk()->assertJsonPath('data.visual_mode', 'team');

        // Kiriman Hermes tanpa alat masuk sebagai rekaman staf.
        $this->assertSame('staff', $this->draft(MarketingDraft::DRAFT)->video_tool);
        $this->actingAs($marketing)->getJson(self::ADMIN)->assertOk()->assertJsonPath('data.video_tools.lemo.styles.tuffero-kabar-dapur', 'Kabar Dapur')->assertJsonPath('data.video_tools.lemo.styles.tuffero-miniatur', 'Miniatur');
    }

    public function test_full_flow_preview_revise_approve_final_and_caption(): void
    {
        $marketing = $this->staff('marketing');
        $draft = $this->draft(extra: ['video_tool' => 'lemo', 'video_style' => 'tuffero-kabar-dapur']);
        $url = self::ADMIN."/{$draft->public_id}/video";

        $this->actingAs($marketing)->postJson("{$url}/start")->assertCreated()->assertJsonPath('data.video.state', 'queued');
        $this->actingAs($marketing)->postJson("{$url}/start")->assertUnprocessable();

        $job = $this->claim();
        $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk()->assertJsonPath('data', null);
        $this->postJson(self::WORKER."/{$job}/progress", ['stage' => 'render', 'message' => 'Merender 40%', 'progress' => 40], $this->worker())->assertOk();
        $this->actingAs($marketing)->getJson(self::ADMIN)->assertJsonPath('data.items.0.video.state', 'working')->assertJsonPath('data.items.0.video.jobs.0.stage', 'render');

        $this->post(self::WORKER."/{$job}/preview", ['video' => $this->mp4()], $this->worker())->assertOk()->assertJsonPath('data.status', 'review');
        $preview = $this->actingAs($marketing)->getJson(self::ADMIN)->json('data.items.0.video.jobs.0.preview_url');
        $this->actingAs($marketing)->get($preview)->assertOk()->assertHeader('Content-Type', 'video/mp4');

        // Revisi lewat prompt: versi 2 membawa prompt dan riwayatnya sampai ke pekerja.
        $this->actingAs($marketing)->postJson("{$url}/revise", ['prompt' => 'Caption pertama lebih pelan.'])->assertCreated()->assertJsonPath('data.video.state', 'queued');
        $second = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertJsonPath('data.version', 2)->assertJsonPath('data.prompt', 'Caption pertama lebih pelan.')
            ->assertJsonPath('data.draft.video_style', 'tuffero-kabar-dapur')->json('data.id');
        $this->assertTrue(AuditLog::where('action', 'marketing_draft.video_revised')->exists());

        // Pekerja bertanya, Marketing menjawab lewat kotak prompt (versi 3).
        $this->postJson(self::WORKER."/{$second}/ask", ['question' => 'Pakai musik versi 1 atau 2?'], $this->worker())->assertOk();
        $this->actingAs($marketing)->getJson(self::ADMIN)->assertJsonPath('data.items.0.video.state', 'needs_input');
        $this->actingAs($marketing)->postJson("{$url}/revise", ['prompt' => 'Versi 2.'])->assertCreated();
        $third = $this->claim();
        $this->post(self::WORKER."/{$third}/preview", ['video' => $this->mp4()], $this->worker())->assertOk();

        $this->actingAs($marketing)->postJson("{$url}/approve")->assertOk()->assertJsonPath('data.video.state', 'finalizing');
        $final = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertJsonPath('data.kind', 'final')->json('data.id');
        // Final tidak boleh lewat endpoint preview, dan preview tidak boleh lewat endpoint final.
        $this->post(self::WORKER."/{$final}/preview", ['video' => $this->mp4()], $this->worker())->assertUnprocessable();
        $this->post(self::WORKER."/{$final}/final", ['video' => $this->mp4(), 'cover' => UploadedFile::fake()->image('c.jpg', 1080, 1920)], $this->worker())->assertOk()->assertJsonPath('data.status', 'done');

        Queue::assertPushed(GenerateVideoCaption::class, fn ($job) => $job->draftId === $draft->id && $job->userId === $marketing->id);
        $data = $this->actingAs($marketing)->getJson(self::ADMIN)->json('data.items.0.video');
        $this->assertSame('final_ready', $data['state']);
        $this->assertSame($marketing->name, $data['approved_by']);
        $this->actingAs($marketing)->get($data['final']['video_url'].'?download=1')->assertOk()->assertDownload("draf-{$draft->number}-video.mp4");
        $this->actingAs($marketing)->get($data['final']['cover_url'])->assertOk()->assertHeader('Content-Type', 'image/webp');

        // Brief caption dari judul, hook, narasi, dan saran caption storyboard.
        $brief = GenerateVideoCaption::brief($draft->refresh());
        $this->assertStringContainsString('Macaron di kulkas', $brief);
        $this->assertStringContainsString('Saran caption', $brief);
    }

    public function test_worker_endpoints_require_their_own_token_and_reject_fake_mp4(): void
    {
        config(['services.video_worker.token' => null]);
        $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertNotFound();
        config(['services.video_worker.token' => self::TOKEN]);
        $this->postJson(self::WORKER.'/claim')->assertUnauthorized();
        // token baca editor video tidak membuka jalur pekerja
        $this->postJson(self::WORKER.'/claim', [], ['Authorization' => 'Bearer token-editor-video-uji-yang-panjangnya-lebih-dari-32'])->assertUnauthorized();

        $marketing = $this->staff('marketing');
        $draft = $this->draft();
        $this->actingAs($marketing)->postJson(self::ADMIN."/{$draft->public_id}/video/start")->assertCreated();
        $job = $this->claim();

        $fake = UploadedFile::fake()->createWithContent('v.mp4', str_repeat('A', 200))->mimeType('video/mp4');
        $this->post(self::WORKER."/{$job}/preview", ['video' => $fake], $this->worker())->assertUnprocessable();
        $this->post(self::WORKER."/{$job}/preview", ['video' => UploadedFile::fake()->create('v.mp4', 102401, 'video/mp4')], $this->worker())->assertUnprocessable();
        $this->postJson(self::WORKER."/{$job}/progress", ['stage' => 'meledak', 'progress' => 10], $this->worker())->assertUnprocessable();
    }

    public function test_only_approved_video_drafts_can_start_and_permissions_are_enforced(): void
    {
        $marketing = $this->staff('marketing');
        $warehouse = $this->staff('warehouse');
        $owner = $this->staff('owner');

        $inReview = $this->draft(MarketingDraft::IN_REVIEW);
        $this->actingAs($marketing)->postJson(self::ADMIN."/{$inReview->public_id}/video/start")->assertUnprocessable();

        $draft = $this->draft();
        // Gudang tidak bisa memulai; Pemilik hanya punya izin melihat dan memutuskan naskah, bukan produksi video.
        $this->actingAs($warehouse)->postJson(self::ADMIN."/{$draft->public_id}/video/start")->assertForbidden();
        $this->actingAs($owner)->postJson(self::ADMIN."/{$draft->public_id}/video/start")->assertForbidden();
        $this->actingAs($marketing)->postJson(self::ADMIN."/{$draft->public_id}/video/start")->assertCreated();
        $job = $this->claim();
        $this->post(self::WORKER."/{$job}/preview", ['video' => $this->mp4()], $this->worker())->assertOk();
        $this->actingAs($owner)->postJson(self::ADMIN."/{$draft->public_id}/video/approve")->assertForbidden();

        // Preview draf lain menjawab 404 (IDOR).
        $other = $this->draft();
        $jobId = MarketingVideoJob::where('public_id', $job)->value('public_id');
        $this->actingAs($marketing)->get(self::ADMIN."/{$other->public_id}/video/jobs/{$jobId}/preview")->assertNotFound();
    }

    public function test_cancel_and_stale_jobs_free_the_draft(): void
    {
        $marketing = $this->staff('marketing');
        $draft = $this->draft();
        $url = self::ADMIN."/{$draft->public_id}/video";

        $this->actingAs($marketing)->postJson("{$url}/start")->assertCreated();
        $queued = MarketingVideoJob::where('marketing_draft_id', $draft->id)->firstOrFail();
        $this->actingAs($marketing)->postJson("{$url}/jobs/{$queued->public_id}/cancel")->assertOk()->assertJsonPath('data.video.state', 'idle');
        // Pekerja tidak bisa melapor untuk pekerjaan yang dibatalkan.
        $this->postJson(self::WORKER."/{$queued->public_id}/progress", ['stage' => 'render', 'progress' => 5], $this->worker())->assertUnprocessable();

        $this->actingAs($marketing)->postJson("{$url}/start")->assertCreated();
        $job = $this->claim();
        MarketingVideoJob::where('public_id', $job)->update(['heartbeat_at' => now()->subHours(2)]);
        $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertJsonPath('data', null);
        $this->assertSame(MarketingVideoJob::FAILED, MarketingVideoJob::where('public_id', $job)->value('status'));
        // Setelah gagal, Marketing bisa mencoba lagi lewat revisi.
        $this->actingAs($marketing)->postJson("{$url}/revise", ['prompt' => 'Coba lagi.'])->assertCreated();
    }

    public function test_draft_without_narration_sends_no_voice_to_the_worker(): void
    {
        $marketing = $this->staff('marketing');
        $draft = $this->draft();
        // Validasi: narasi harus boolean; draf lama/baru bawaannya bernarasi.
        $this->assertTrue($draft->narration);
        $this->actingAs($marketing)->patchJson(self::ADMIN."/{$draft->public_id}", ['title' => $draft->title, 'body' => $draft->body, 'narration' => 'kadang'])->assertUnprocessable()->assertJsonValidationErrors('narration');
        $draft->forceFill(['narration' => false, 'voice' => 'satria'])->save();

        $this->actingAs($marketing)->postJson(self::ADMIN."/{$draft->public_id}/video/start")->assertCreated();
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk()->json('data');
        $this->assertFalse($job['draft']['narration']);
        $this->assertNull($job['draft']['voice']);
        $this->assertSame([], $job['draft']['assets']);
    }

    public function test_draft_revision_attachments_reach_the_worker_and_follow_permissions(): void
    {
        $marketing = $this->staff('marketing');
        $draft = $this->draft();
        $assets = self::ADMIN."/{$draft->public_id}/video/assets";

        // Hanya draf video yang sudah disetujui; hanya yang boleh mengelola draf.
        $pending = $this->draft(MarketingDraft::IN_REVIEW);
        $this->actingAs($marketing)->postJson(self::ADMIN."/{$pending->public_id}/video/assets", ['file' => UploadedFile::fake()->createWithContent('a.txt', 'halo')])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->actingAs($this->staff('customer-service'))->postJson($assets, ['file' => UploadedFile::fake()->createWithContent('a.txt', 'halo')])->assertForbidden();

        $video = $this->actingAs($marketing)->postJson($assets, ['file' => UploadedFile::fake()->image('salah.png', 800, 600)])->assertCreated()->json('data.video');
        $this->assertSame(['image', 'salah.png', 10], [$video['assets'][0]['kind'], $video['assets'][0]['name'], $video['max_assets']]);
        $asset = $draft->assets()->firstOrFail();
        $this->assertStringStartsWith("marketing-videos/{$draft->id}/bahan/", $asset->path);
        $this->assertSame('image/webp', $asset->mime);
        $this->assertTrue(AuditLog::where('action', 'marketing_draft.asset_added')->exists());
        $this->actingAs($marketing)->get($video['assets'][0]['url'])->assertOk();
        // Lampiran draf lain tidak bisa dibuka lewat draf ini.
        $other = $this->draft();
        $this->actingAs($marketing)->get(self::ADMIN."/{$other->public_id}/video/assets/{$asset->public_id}")->assertNotFound();

        // Pekerja menerima lampiran dan bisa mengunduhnya selama berjalan; lampiran terkunci selama itu.
        $this->actingAs($marketing)->postJson(self::ADMIN."/{$draft->public_id}/video/start")->assertCreated();
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk()->json('data');
        $this->assertTrue($job['draft']['narration']);
        $this->assertSame(['number' => 1, 'kind' => 'image', 'name' => 'salah.png', 'extension' => 'webp'], array_diff_key($job['draft']['assets'][0], ['url' => 1]));
        $this->withHeaders($this->worker())->get($job['draft']['assets'][0]['url'])->assertOk();
        $this->actingAs($marketing)->deleteJson($video['assets'][0]['url'])->assertUnprocessable();

        $this->postJson(self::WORKER."/{$job['id']}/fail", ['error' => 'uji'], $this->worker())->assertOk();
        $this->withHeaders($this->worker())->get($job['draft']['assets'][0]['url'])->assertNotFound();
        $this->actingAs($marketing)->deleteJson($video['assets'][0]['url'])->assertOk()->assertJsonCount(0, 'data.video.assets');
        Storage::disk('local')->assertMissing($asset->path);
        $this->assertTrue(AuditLog::where('action', 'marketing_draft.asset_deleted')->exists());
    }

    public function test_worker_reports_elevenlabs_balance_and_forms_show_it(): void
    {
        $marketing = $this->staff('marketing');
        $owner = $this->staff('owner');
        $this->actingAs($marketing)->getJson(self::ADMIN)->assertOk()->assertJsonPath('data.elevenlabs', null);

        $url = '/api/v1/integrations/video-worker/elevenlabs';
        $this->postJson($url, ['character_limit' => 30000, 'character_count' => 100])->assertUnauthorized();
        $this->postJson($url, ['character_limit' => -1, 'character_count' => 100], $this->worker())->assertUnprocessable()->assertJsonValidationErrors('character_limit');
        $this->postJson($url, ['character_limit' => 30000, 'character_count' => 100, 'next_reset_unix' => 1798675200], $this->worker())->assertOk()
            ->assertJsonPath('data.remaining', 29900)->assertJsonPath('data.low', false);
        $this->actingAs($marketing)->getJson(self::ADMIN)->assertJsonPath('data.elevenlabs.remaining', 29900)->assertJsonPath('data.elevenlabs.limit', 30000);

        // Sisa di bawah satu part narasi = dikunci di formulir (low), juga di Studio Video.
        $this->postJson($url, ['character_limit' => 30000, 'character_count' => 29990], $this->worker())->assertOk();
        $this->actingAs($marketing)->getJson(self::ADMIN)->assertJsonPath('data.elevenlabs.remaining', 10)->assertJsonPath('data.elevenlabs.low', true);
        $this->actingAs($owner)->getJson('/api/v1/admin/studio-videos')->assertOk()->assertJsonPath('data.elevenlabs.low', true);
        // Pemakaian melebihi batas tidak membuat sisa negatif.
        $this->postJson($url, ['character_limit' => 30000, 'character_count' => 30500], $this->worker())->assertJsonPath('data.remaining', 0);
    }
}
