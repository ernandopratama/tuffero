<?php

namespace Tests\Feature;

use App\Models\MarketingDraft;
use App\Models\StudioVideo;
use App\Models\User;
use App\Services\MarketingDraftService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * D-210: Studio Video jadi satu tempat produksi video. Marketing membuat video brand (Tuffero/King Abdi) yang terlihat tim dan penyetuju,
 * render final hanya setelah disetujui Pemilik, Admin Toko, atau Super Admin. Video bebas Pemilik tidak terlihat Marketing. Alat
 * Rekaman staf menerima satu suara VO; format 9:16 atau 1:1; draf skrip video yang disetujui dibuka sebagai video Studio.
 */
class StudioVideoBrandTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/studio-videos';

    private const WORKER = '/api/v1/integrations/video-worker/jobs';

    private const TOKEN = 'token-pekerja-video-uji-yang-panjangnya-lebih-dari-32';

    private const FORM = ['title' => 'Nastar Sultan', 'prompt' => 'Video tekstur nastar yang lembut, tidak keras.', 'video_tool' => 'lemo', 'video_style' => 'caption-news', 'narration' => true, 'narration_language' => 'id', 'platform' => 'instagram', 'brand' => 'tuffero'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['services.video_worker.token' => self::TOKEN, 'marketing.studio_tools.staff.enabled' => true]);
        Storage::fake('local');
        Queue::fake();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array<string, string> */
    private function worker(): array
    {
        return ['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json'];
    }

    private function mp4(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('v.mp4', "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2mp41".str_repeat("\x00", 64))->mimeType('video/mp4');
    }

    private function wav(string $name = 'vo.wav'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, 'RIFF'.pack('V', 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', 0));
    }

    /** Video brand sampai preview siap ditinjau. */
    private function toReview(User $marketing, array $form = []): string
    {
        $id = $this->actingAs($marketing)->postJson(self::URL, [...self::FORM, ...$form])->assertCreated()->json('data.item.id');
        $this->actingAs($marketing)->postJson(self::URL."/{$id}/video/start")->assertCreated();
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->json('data.id');
        $this->post(self::WORKER."/{$job}/preview", ['video' => $this->mp4()], $this->worker())->assertOk();

        return $id;
    }

    public function test_brand_videos_are_team_videos_and_free_videos_stay_private(): void
    {
        $marketing = $this->staff('marketing');
        $colleague = $this->staff('marketing');
        $owner = $this->staff('owner');

        $this->actingAs($marketing)->getJson(self::URL)->assertOk()->assertJsonPath('data.brand_required', true)->assertJsonPath('data.create_workspaces', ['tuffero']);
        $brand = $this->actingAs($marketing)->postJson(self::URL, [...self::FORM, 'brand' => 'king-abdi', 'aspect_ratio' => '1:1'])->assertCreated()
            ->assertJsonPath('data.item.brand', 'king-abdi')->assertJsonPath('data.item.aspect_ratio', '1:1')->assertJsonPath('data.item.needs_approval', true)
            ->assertJsonPath('data.item.can_approve', false)->json('data.item.id');
        $free = $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'brand' => null])->assertCreated()->assertJsonPath('data.item.needs_approval', false)->json('data.item.id');

        $this->assertSame([$brand], array_column($this->actingAs($colleague)->getJson(self::URL)->json('data.items'), 'id'));
        $this->actingAs($colleague)->getJson(self::URL."/{$brand}")->assertOk()->assertJsonPath('data.item.access', 'edit');
        $this->actingAs($colleague)->getJson(self::URL."/{$free}")->assertForbidden();
        $this->actingAs($this->staff('store-admin'))->getJson(self::URL."/{$brand}")->assertOk()->assertJsonPath('data.item.access', 'edit')->assertJsonPath('data.item.can_approve', true);
        $this->actingAs($owner)->getJson(self::URL)->assertOk()->assertJsonCount(2, 'data.items');
        $this->actingAs($colleague)->deleteJson(self::URL."/{$brand}")->assertForbidden();

        // Marketing tidak bisa membuat video bebas atau mengubah videonya jadi tanpa brand; brand hanya di ruang Tuffero.
        $this->actingAs($marketing)->postJson(self::URL, [...self::FORM, 'brand' => null])->assertUnprocessable()->assertJsonValidationErrors('brand');
        $this->actingAs($marketing)->patchJson(self::URL."/{$brand}", [...self::FORM, 'brand' => null])->assertUnprocessable()->assertJsonValidationErrors('brand');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'workspace' => 'akc'])->assertUnprocessable()->assertJsonValidationErrors('brand');
        $this->actingAs($marketing)->postJson(self::URL, [...self::FORM, 'aspect_ratio' => '16:9'])->assertUnprocessable()->assertJsonValidationErrors('aspect_ratio');
    }

    public function test_only_approvers_can_send_a_brand_video_to_final_render(): void
    {
        $marketing = $this->staff('marketing');
        $id = $this->toReview($marketing);
        $url = self::URL."/{$id}/video";

        $this->actingAs($marketing)->postJson("{$url}/approve")->assertForbidden();
        $this->actingAs($this->staff('marketing'))->postJson("{$url}/approve")->assertForbidden();
        // Marketing tetap bisa merevisi selama menunggu persetujuan.
        $this->actingAs($marketing)->postJson("{$url}/revise", ['prompt' => 'Teks layar lebih besar.'])->assertSuccessful();
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->json('data.id');
        $this->post(self::WORKER."/{$job}/preview", ['video' => $this->mp4()], $this->worker())->assertOk();

        $admin = $this->staff('store-admin');
        $this->actingAs($admin)->postJson("{$url}/approve")->assertOk()->assertJsonPath('data.video.state', 'finalizing');
        $this->assertSame($admin->id, StudioVideo::first()->video_approved_by_user_id);
    }

    public function test_owner_is_also_an_approver(): void
    {
        $id = $this->toReview($this->staff('marketing'));

        $this->actingAs($this->staff('owner'))->postJson(self::URL."/{$id}/video/approve")->assertOk()->assertJsonPath('data.video.state', 'finalizing');
    }

    public function test_worker_gets_brand_format_narration_and_the_single_vo_track(): void
    {
        $marketing = $this->staff('marketing');
        $id = $this->actingAs($marketing)->postJson(self::URL, [...self::FORM, 'video_tool' => 'staff', 'video_style' => null, 'aspect_ratio' => '1:1', 'narration_text' => '  Nastar Sultan teksturnya lembut.  '])
            ->assertCreated()->assertJsonPath('data.item.narration_text', 'Nastar Sultan teksturnya lembut.')->json('data.item.id');
        $assets = self::URL."/{$id}/assets";

        // Rekaman staf butuh minimal satu foto atau klip.
        $this->actingAs($marketing)->postJson(self::URL."/{$id}/video/start")->assertUnprocessable()->assertJsonValidationErrors('video');
        $this->actingAs($marketing)->postJson($assets, ['file' => $this->wav()])->assertCreated()->assertJsonPath('data.item.assets.0.kind', 'audio');
        $this->actingAs($marketing)->postJson($assets, ['file' => $this->wav('vo2.wav')])->assertUnprocessable()->assertJsonValidationErrors('file');
        $item = $this->actingAs($marketing)->postJson($assets, ['file' => $this->mp4()])->assertCreated()->json('data.item');
        $this->assertStringStartsWith('audio/', $this->actingAs($marketing)->get($item['assets'][0]['url'])->assertOk()->headers->get('Content-Type'));
        $this->actingAs($marketing)->postJson(self::URL."/{$id}/video/start")->assertCreated();

        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk()->json('data');
        $this->assertTrue($job['brand']);
        $this->assertSame('tuffero', $job['draft']['brand_key']);
        $this->assertSame('1:1', $job['draft']['aspect_ratio']);
        $this->assertSame('staff', $job['draft']['video_tool']);
        $this->assertSame('Nastar Sultan teksturnya lembut.', $job['draft']['narration_text']);
        $this->assertSame(['audio', 'video'], array_column($job['draft']['assets'], 'kind'));
        $this->withHeaders($this->worker())->get($job['draft']['assets'][0]['url'])->assertOk();

        // Suara VO hanya untuk Rekaman staf.
        $lemo = $this->actingAs($marketing)->postJson(self::URL, self::FORM)->json('data.item.id');
        $this->actingAs($marketing)->postJson(self::URL."/{$lemo}/assets", ['file' => $this->wav()])->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_staff_tool_stays_hidden_until_enabled(): void
    {
        config(['marketing.studio_tools.staff.enabled' => false]);
        $marketing = $this->staff('marketing');

        $this->assertArrayNotHasKey('staff', $this->actingAs($marketing)->getJson(self::URL)->json('data.tools'));
        $this->actingAs($marketing)->postJson(self::URL, [...self::FORM, 'video_tool' => 'staff', 'video_style' => null])->assertUnprocessable()->assertJsonValidationErrors('video_tool');
    }

    public function test_an_approved_video_draft_opens_once_in_studio_with_its_storyboard(): void
    {
        $marketing = $this->staff('marketing');
        $draft = app(MarketingDraftService::class)->create(['type' => 'video_script', 'title' => 'Nastar peot', 'body' => 'Naskah tentang nastar yang peot.', 'video_tool' => 'lemo', 'video_style' => 'tuffero-kabar-dapur', 'platform' => 'tiktok'], null);
        $url = "/api/v1/admin/marketing-drafts/{$draft->public_id}/studio";

        $this->actingAs($marketing)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('studio');
        $draft->forceFill(['status' => MarketingDraft::APPROVED, 'storyboard_status' => MarketingDraft::STORYBOARD_READY, 'storyboard' => ['scenes' => [['voice_over' => 'Halo']]]])->save();

        $id = $this->actingAs($marketing)->postJson($url)->assertCreated()->assertJsonPath('data.item.brand', 'tuffero')->assertJsonPath('data.item.video_tool', 'lemo')
            ->assertJsonPath('data.item.video_style', 'tuffero-kabar-dapur')->assertJsonPath('data.item.platform', 'tiktok')
            ->assertJsonPath('data.item.source_draft.id', $draft->public_id)->json('data.item.id');
        $this->actingAs($this->staff('marketing'))->postJson($url)->assertOk()->assertJsonPath('data.item.id', $id);
        $this->assertSame(1, StudioVideo::count());
        $this->assertSame($id, $this->actingAs($marketing)->getJson('/api/v1/admin/marketing-drafts?type=video_script')->assertOk()->collect('data.items')->firstWhere('id', $draft->public_id)['studio_video_id']);

        // Hanya akun yang boleh membuat video Tuffero di Studio.
        $this->actingAs($this->staff('customer-service'))->postJson($url)->assertForbidden();

        $this->actingAs($marketing)->postJson(self::URL."/{$id}/video/start")->assertCreated();
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->json('data');
        $this->assertSame('studio', $job['subject']);
        $this->assertSame([['voice_over' => 'Halo']], $job['draft']['storyboard']['scenes']);
    }
}
