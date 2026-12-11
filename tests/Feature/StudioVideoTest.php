<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoCaption;
use App\Models\AuditLog;
use App\Models\CaptionGeneration;
use App\Models\MarketingDraft;
use App\Models\MarketingVideoJob;
use App\Models\StudioVideo;
use App\Models\User;
use App\Services\CaptionGenerator;
use App\Services\Marketing\MarketingModel;
use App\Services\MarketingDraftService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * D-167: Studio Video untuk Pemilik dan Super Admin. Isian divalidasi, produksi lewat antrean pekerja yang sama dengan draf
 * Marketing (subjek studio, tanpa brand), file hanya untuk pemegang `studio.manage`, dan caption tanpa aturan brand Tuffero yang
 * tidak tampil di riwayat Generator Caption Marketing.
 */
class StudioVideoTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/studio-videos';

    private const WORKER = '/api/v1/integrations/video-worker/jobs';

    private const TOKEN = 'token-pekerja-video-uji-yang-panjangnya-lebih-dari-32';

    private const FORM = ['title' => 'Cara kerja roket', 'prompt' => 'Jelaskan cara kerja roket dengan animasi sederhana.', 'video_tool' => 'lemo', 'video_style' => 'caption-news', 'narration' => true, 'narration_language' => 'en', 'platform' => 'tiktok'];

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

    public function test_only_owner_and_super_admin_use_the_studio(): void
    {
        foreach (['customer-service', 'warehouse'] as $role) {
            $this->actingAs($this->staff($role))->getJson(self::URL)->assertForbidden();
            $this->actingAs($this->staff($role))->postJson(self::URL, self::FORM)->assertForbidden();
        }
        // D-210: Admin Toko membuka Studio untuk menyetujui video brand, tetapi tidak membuat video; Marketing wajib memilih brand.
        $this->actingAs($this->staff('store-admin'))->getJson(self::URL)->assertOk()->assertJsonPath('data.can_create', false);
        $this->actingAs($this->staff('store-admin'))->postJson(self::URL, self::FORM)->assertForbidden();
        $this->actingAs($this->staff('marketing'))->postJson(self::URL, self::FORM)->assertUnprocessable()->assertJsonValidationErrors('brand');
        foreach (['owner', 'super-admin'] as $role) {
            $this->actingAs($this->staff($role))->getJson(self::URL)->assertOk()->assertJsonPath('data.tools.lemo.styles.caption-news', 'Caption News')
                ->assertJsonPath('data.languages.en', 'Inggris');
        }

        // Tanpa MFA ditolak walau rolenya benar.
        $noMfa = User::factory()->create(['mfa_totp_confirmed_at' => null]);
        $noMfa->assignRole('owner');
        $this->actingAs($noMfa)->getJson(self::URL)->assertForbidden();

        // Draf Marketing tidak bisa dibuka lewat rute studio, dan sebaliknya.
        $draft = app(MarketingDraftService::class)->create(['type' => 'video_script', 'title' => 'Draf', 'body' => 'Isi'], null);
        $this->actingAs($this->staff('owner'))->postJson(self::URL."/{$draft->public_id}/video/start")->assertNotFound();
    }

    public function test_form_is_validated(): void
    {
        $owner = $this->staff('owner');

        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'video_tool' => 'staff', 'video_style' => null])->assertUnprocessable()->assertJsonValidationErrors('video_tool');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'video_style' => null])->assertUnprocessable()->assertJsonValidationErrors('video_style');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'video_tool' => 'veo', 'video_style' => 'A'])->assertUnprocessable()->assertJsonValidationErrors('video_style');
        // Blender disiapkan tapi tersembunyi sampai dinyalakan (STUDIO_BLENDER_ENABLED).
        config(['marketing.studio_tools.blender.enabled' => false]);
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'video_tool' => 'blender', 'video_style' => null])->assertUnprocessable()->assertJsonValidationErrors('video_tool');
        $this->assertArrayNotHasKey('blender', $this->actingAs($owner)->getJson(self::URL)->json('data.tools'));
        config(['marketing.studio_tools.blender.enabled' => true]);
        $this->assertArrayHasKey('blender', $this->actingAs($owner)->getJson(self::URL)->json('data.tools'));
        // D-209: Blender punya enam gaya, jadi gaya wajib dipilih.
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'video_tool' => 'blender', 'video_style' => null])->assertUnprocessable()->assertJsonValidationErrors('video_style');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'video_tool' => 'blender', 'video_style' => 'A'])->assertUnprocessable()->assertJsonValidationErrors('video_style');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'video_tool' => 'blender', 'video_style' => 'toon'])->assertCreated()
            ->assertJsonPath('data.item.video_tool', 'blender')->assertJsonPath('data.item.video_style', 'toon');
        config(['marketing.studio_tools.blender.enabled' => false]);
        // Gaya D (clay) hanya ada di Studio Video, tidak di draf Marketing.
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'video_tool' => 'kit3d', 'video_style' => 'D'])->assertCreated()->assertJsonPath('data.item.video_style', 'D');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'narration_language' => null])->assertUnprocessable()->assertJsonValidationErrors('narration_language');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'narration_language' => 'xx'])->assertUnprocessable()->assertJsonValidationErrors('narration_language');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'prompt' => 'pendek'])->assertUnprocessable()->assertJsonValidationErrors('prompt');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'voice' => 'arunika'])->assertUnprocessable()->assertJsonValidationErrors('voice');
        // Suara pilihan tersimpan; tanpa narasi, suara dikosongkan (D-177).
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'voice' => 'satria'])->assertCreated()->assertJsonPath('data.item.voice', 'satria');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'narration' => false, 'voice' => 'satria'])->assertCreated()->assertJsonPath('data.item.voice', null);

        $id = $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'narration' => false, 'narration_language' => null, 'video_tool' => 'veo', 'video_style' => ''])->assertCreated()
            ->assertJsonPath('data.item.video_style', null)->assertJsonPath('data.item.narration', false)->assertJsonPath('data.item.narration_language', 'id')
            ->assertJsonPath('data.item.video.state', 'idle')->json('data.item.id');
        $this->actingAs($owner)->patchJson(self::URL."/{$id}", self::FORM)->assertOk()->assertJsonPath('data.item.video_tool', 'lemo');
        $this->assertTrue(AuditLog::where('action', 'studio_video.created')->exists());

        // Setelah produksi dimulai, isian dikunci; perubahan lewat revisi prompt.
        $this->actingAs($owner)->postJson(self::URL."/{$id}/video/start")->assertCreated();
        $this->actingAs($owner)->patchJson(self::URL."/{$id}", self::FORM)->assertUnprocessable()->assertJsonValidationErrors('video');
    }

    public function test_full_flow_through_the_shared_worker_queue(): void
    {
        $owner = $this->staff('owner');
        $id = $this->actingAs($owner)->postJson(self::URL, self::FORM)->assertCreated()->json('data.item.id');
        $url = self::URL."/{$id}/video";

        $this->actingAs($owner)->postJson("{$url}/start")->assertCreated()->assertJsonPath('data.video.state', 'queued');

        // Pekerja menerima subjek studio tanpa brand, prompt pembuat sebagai body, dan bahasa narasi.
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk()
            ->assertJsonPath('data.subject', 'studio')->assertJsonPath('data.brand', false)->assertJsonPath('data.folder', 'studio-'.StudioVideo::first()->id)
            ->assertJsonPath('data.draft.body', self::FORM['prompt'])->assertJsonPath('data.draft.narration_language', 'en')
            ->assertJsonPath('data.draft.video_style', 'caption-news')->assertJsonPath('data.draft.references', [])->assertJsonPath('data.draft.voice', 'velora')->json('data.id');

        $this->post(self::WORKER."/{$job}/preview", ['video' => $this->mp4()], $this->worker())->assertOk()->assertJsonPath('data.status', 'review');
        $this->assertStringStartsWith('studio-videos/', StudioVideo::first()->videoJobs()->first()->preview_path);
        $preview = $this->actingAs($owner)->getJson(self::URL)->assertJsonPath('data.items.0.video.state', 'review')->json('data.items.0.video.jobs.0.preview_url');
        $this->assertStringStartsWith(self::URL, $preview);
        $this->actingAs($owner)->get($preview)->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->actingAs($this->staff('marketing'))->get($preview)->assertForbidden();
        // Pemakaian AI dari pekerja (D-169): tersimpan per versi dan dijumlah per video; nama model divalidasi.
        $usage = ['cost_usd' => 5.1918, 'turns' => 14, 'duration_ms' => 144584, 'models' => [
            ['name' => 'claude-opus-5-5', 'input' => 168, 'output' => 41925, 'cache_read' => 14035576, 'cache_write' => 187597, 'cost_usd' => 5.1471],
            ['name' => 'claude-haiku-5-5', 'input' => 178178, 'output' => 7268, 'cache_read' => 50523, 'cache_write' => 102577, 'cost_usd' => 0.0448],
        ]];
        $this->postJson(self::WORKER."/{$job}/usage", ['cost_usd' => 1, 'models' => [['name' => 'Bad Name!', 'input' => 1, 'output' => 1, 'cache_read' => 0, 'cache_write' => 0, 'cost_usd' => 1]]], $this->worker())->assertUnprocessable();
        $this->postJson(self::WORKER."/{$job}/usage", $usage)->assertUnauthorized();
        $this->postJson(self::WORKER."/{$job}/usage", $usage, $this->worker())->assertOk();
        $this->actingAs($owner)->getJson(self::URL."/{$id}")->assertJsonPath('data.item.video.ai_cost_usd', 5.1918)
            ->assertJsonPath('data.item.video.jobs.0.ai.tokens_out', 49193)->assertJsonPath('data.item.video.jobs.0.ai.models.1.name', 'claude-haiku-5-5');

        // Halaman detail: satu video, thumbnail dari preview terakhir; Marketing tidak boleh membuka.
        $this->actingAs($owner)->getJson(self::URL."/{$id}")->assertOk()->assertJsonPath('data.item.id', $id)
            ->assertJsonPath('data.item.thumb.type', 'video')->assertJsonPath('data.tools.lemo.label', 'Lemo');
        $this->actingAs($this->staff('marketing'))->getJson(self::URL."/{$id}")->assertForbidden();

        $this->actingAs($owner)->postJson("{$url}/revise", ['prompt' => 'Narasi lebih pelan.'])->assertCreated();
        $second = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertJsonPath('data.version', 2)->assertJsonPath('data.prompt', 'Narasi lebih pelan.')->json('data.id');
        $this->post(self::WORKER."/{$second}/preview", ['video' => $this->mp4()], $this->worker())->assertOk();

        // Revisi atau final yang dibatalkan saat antre mengembalikan preview terakhir ke tinjauan (bukan "belum dibuat").
        $this->actingAs($owner)->postJson("{$url}/revise", ['prompt' => 'Salah ketik, batalkan.'])->assertCreated();
        $wrong = StudioVideo::first()->videoJobs()->where('version', 3)->first();
        $this->actingAs($owner)->postJson("{$url}/jobs/{$wrong->public_id}/cancel")->assertOk()->assertJsonPath('data.video.state', 'review');
        $this->actingAs($owner)->postJson("{$url}/approve")->assertOk()->assertJsonPath('data.video.state', 'finalizing');
        $cancelFinal = StudioVideo::first()->videoJobs()->where('version', 4)->first();
        $this->actingAs($owner)->postJson("{$url}/jobs/{$cancelFinal->public_id}/cancel")->assertOk()->assertJsonPath('data.video.state', 'review');
        $this->assertNull(StudioVideo::first()->video_approved_at);

        $this->actingAs($owner)->postJson("{$url}/approve")->assertOk()->assertJsonPath('data.video.state', 'finalizing');
        $final = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertJsonPath('data.kind', 'final')->json('data.id');
        $cover = UploadedFile::fake()->image('c.jpg', 1080, 1920);
        $this->post(self::WORKER."/{$final}/final", ['video' => $this->mp4(), 'cover' => $cover], $this->worker())->assertOk();

        $studio = StudioVideo::first();
        $this->assertSame('final_ready', $studio->videoState());
        $this->actingAs($owner)->getJson(self::URL."/{$id}")->assertJsonPath('data.item.thumb.type', 'image');
        $this->assertStringStartsWith('studio-videos/', $studio->final_video_path);
        Queue::assertPushed(GenerateVideoCaption::class, fn (GenerateVideoCaption $job) => $job->studio && $job->draftId === $studio->id && $job->userId === $owner->id);
        $this->actingAs($owner)->get("{$url}/final/video?download=1")->assertOk()->assertDownload("studio-{$studio->id}-video.mp4");
        $this->assertTrue(AuditLog::where('action', 'studio_video.video_final_uploaded')->exists());

        // Draf Marketing tidak ikut tersentuh.
        $this->assertSame(0, MarketingDraft::count());
    }

    public function test_delete_removes_versions_files_and_caption_but_not_while_working(): void
    {
        $owner = $this->staff('owner');
        $id = $this->actingAs($owner)->postJson(self::URL, self::FORM)->json('data.item.id');
        $studio = StudioVideo::first();

        // Marketing tidak boleh menghapus.
        $this->actingAs($this->staff('marketing'))->deleteJson(self::URL."/{$id}")->assertForbidden();

        // Selama laptop editor mengerjakannya, hapus ditolak.
        $this->actingAs($owner)->postJson(self::URL."/{$id}/video/start")->assertCreated();
        $this->actingAs($owner)->deleteJson(self::URL."/{$id}")->assertUnprocessable()->assertJsonValidationErrors('video');
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->json('data.id');
        $this->actingAs($owner)->deleteJson(self::URL."/{$id}")->assertUnprocessable();

        // Preview siap: boleh dihapus; versi, file, dan caption studio ikut hilang.
        $this->post(self::WORKER."/{$job}/preview", ['video' => $this->mp4()], $this->worker())->assertOk();
        $preview = $studio->videoJobs()->first()->preview_path;
        Storage::disk('local')->assertExists($preview);
        $caption = new CaptionGeneration(['platform' => 'tiktok', 'brief' => 'b', 'captions' => ['x']]);
        $caption->forceFill(['studio' => true])->save();
        $studio->forceFill(['caption_generation_id' => $caption->id])->save();

        $this->actingAs($owner)->deleteJson(self::URL."/{$id}")->assertOk();
        $this->assertSame(0, StudioVideo::count());
        $this->assertSame(0, MarketingVideoJob::count());
        $this->assertSame(0, CaptionGeneration::count());
        Storage::disk('local')->assertMissing($preview);
        $this->assertTrue(AuditLog::where('action', 'studio_video.deleted')->exists());
        $this->actingAs($owner)->deleteJson(self::URL."/{$id}")->assertNotFound();
    }

    public function test_assets_upload_by_content_type_reach_the_worker_and_lock_while_working(): void
    {
        $owner = $this->staff('owner');
        $id = $this->actingAs($owner)->postJson(self::URL, self::FORM)->json('data.item.id');
        $assets = self::URL."/{$id}/assets";

        // Marketing tidak boleh; berkas berbahaya berlabel .jpg ditolak dari isinya.
        $this->actingAs($this->staff('marketing'))->postJson($assets, ['file' => UploadedFile::fake()->createWithContent('a.txt', 'halo')])->assertForbidden();
        $exe = tempnam(sys_get_temp_dir(), 'exe');
        file_put_contents($exe, "MZ\x90\x00".str_repeat("\x00", 200));
        $this->actingAs($owner)->postJson($assets, ['file' => new UploadedFile($exe, 'foto.jpg', null, null, true)])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->actingAs($owner)->postJson($assets, ['file' => UploadedFile::fake()->image('lapangan padel.png', 800, 600)])->assertCreated()
            ->assertJsonPath('data.item.assets.0.kind', 'image')->assertJsonPath('data.item.assets.0.name', 'lapangan padel.png');
        $this->actingAs($owner)->postJson($assets, ['file' => UploadedFile::fake()->createWithContent('modul.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF")])->assertCreated();
        $this->actingAs($owner)->postJson($assets, ['file' => UploadedFile::fake()->createWithContent('catatan.txt', "Aturan servis padel: di bawah pinggang.\n")])->assertCreated();
        $item = $this->actingAs($owner)->postJson($assets, ['file' => $this->mp4()])->assertCreated()->json('data.item');
        $this->assertSame(['image', 'document', 'text', 'video'], array_column($item['assets'], 'kind'));
        $this->assertSame(10, $item['max_assets']);

        $studio = StudioVideo::where('public_id', $id)->firstOrFail();
        foreach ($studio->assets as $asset) {
            $this->assertStringStartsWith("studio-videos/{$studio->id}/bahan/", $asset->path);
            Storage::disk('local')->assertExists($asset->path);
        }
        $this->assertSame('image/webp', $studio->assets[0]->mime);
        $this->assertTrue(AuditLog::where('action', 'studio_video.asset_added')->exists());

        // Admin bisa membuka bahannya; bahan video lain menjawab 404.
        $this->actingAs($owner)->get($item['assets'][1]['url'])->assertOk()->assertDownload('modul.pdf');
        $other = $this->actingAs($owner)->postJson(self::URL, self::FORM)->json('data.item.id');
        $this->actingAs($owner)->get(self::URL."/{$other}/assets/{$item['assets'][1]['id']}")->assertNotFound();

        // Pekerja menerima daftar bahan dan bisa mengunduhnya selama pekerjaan berjalan; bahan terkunci selama itu.
        $this->actingAs($owner)->postJson(self::URL."/{$id}/video/start")->assertCreated();
        $job = $this->withHeaders($this->worker())->postJson(self::WORKER.'/claim')->assertOk()->json('data');
        $this->assertCount(4, $job['draft']['assets']);
        $this->assertSame(['number' => 2, 'kind' => 'document', 'name' => 'modul.pdf', 'extension' => 'pdf'], array_diff_key($job['draft']['assets'][1], ['url' => 1]));
        $this->withHeaders($this->worker())->get($job['draft']['assets'][1]['url'])->assertOk();
        $this->actingAs($owner)->postJson($assets, ['file' => UploadedFile::fake()->createWithContent('lagi.txt', 'x')])->assertUnprocessable();
        $this->actingAs($owner)->deleteJson($item['assets'][0]['url'])->assertUnprocessable();

        // Selesai: bahan bisa dihapus lagi, dan pekerjaan yang tidak berjalan tidak bisa mengunduh.
        $this->withHeaders($this->worker())->postJson(self::WORKER."/{$job['id']}/fail", ['error' => 'uji'])->assertOk();
        $this->withHeaders($this->worker())->get($job['draft']['assets'][1]['url'])->assertNotFound();
        $this->actingAs($owner)->deleteJson($item['assets'][0]['url'])->assertOk()->assertJsonCount(3, 'data.item.assets');
        Storage::disk('local')->assertMissing($studio->assets[0]->path);
    }

    public function test_caption_has_no_tuffero_brand_and_is_hidden_from_marketing_history(): void
    {
        config(['services.anthropic.key' => 'test-key', 'services.anthropic.marketing_enabled' => true]);
        $model = new class implements MarketingModel
        {
            public array $calls = [];

            public function generate(string $system, string $prompt, bool $search, array $images = []): array
            {
                $this->calls[] = compact('system', 'prompt');

                return ['text' => '{"captions": ["Satu", "Dua", "Tiga"]}', 'sources' => []];
            }
        };
        $this->app->instance(MarketingModel::class, $model);

        $owner = $this->staff('owner');
        $studio = new StudioVideo(self::FORM);
        $studio->forceFill(['created_by_user_id' => $owner->id, 'final_video_path' => 'studio-videos/1/final.mp4', 'video_approved_by_user_id' => $owner->id])->save();

        (new GenerateVideoCaption($studio->id, $owner->id, true))->handle(app(CaptionGenerator::class));

        $studio->refresh();
        $this->assertSame(['Satu', 'Dua', 'Tiga'], $studio->captionGeneration->captions);
        $this->assertTrue($studio->captionGeneration->studio);
        $this->assertStringNotContainsString('Tuffero', $model->calls[0]['system']);
        $this->assertStringNotContainsString('Produk yang boleh disebut', $model->calls[0]['prompt']);
        $this->assertStringContainsString('Bahasa narasi: Inggris', $model->calls[0]['prompt']);

        $marketing = $this->staff('marketing');
        $this->actingAs($marketing)->getJson('/api/v1/admin/caption-generations')->assertOk()->assertJsonCount(0, 'data.items');
        $this->actingAs($marketing)->deleteJson('/api/v1/admin/caption-generations/'.CaptionGeneration::first()->public_id)->assertNotFound();
    }
}
