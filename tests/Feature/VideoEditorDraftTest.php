<?php

namespace Tests\Feature;

use App\Models\MarketingDraft;
use App\Models\User;
use App\Services\MarketingDraftService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * D-163: API baca untuk editor video (token terpisah, hanya draf video disetujui yang storyboard-nya siap),
 * pilihan maskot per draf, dan batas foto acuan yang mengikuti jumlah adegan storyboard (6 sampai 12).
 */
class VideoEditorDraftTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/integrations/video-editor/drafts';

    private const TOKEN = 'token-editor-video-uji-yang-panjangnya-lebih-dari-32';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['services.video_editor.token' => self::TOKEN, 'services.hermes.token' => 'token-hermes-uji-yang-panjangnya-lebih-dari-32-karakter']);
        Storage::fake('local');
        Queue::fake();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** @param int $scenes jumlah adegan storyboard yang siap */
    private function draft(string $status = MarketingDraft::APPROVED, int $scenes = 3, string $type = 'video_script'): MarketingDraft
    {
        $draft = app(MarketingDraftService::class)->create(['type' => $type, 'title' => 'Nastar untuk Natal', 'body' => 'Hook: hadiah keluarga.', 'sources' => 'x', 'source_period' => 'x'], null);
        $storyboard = ['hook' => 'Hook', 'scenes' => array_fill(0, $scenes, ['seconds' => 3, 'visual' => 'Nastar', 'source' => 'rekam', 'on_screen_text' => 'Teks', 'voice_over' => 'Halo'])];
        $draft->forceFill(['status' => $status, 'storyboard' => $storyboard, 'storyboard_status' => MarketingDraft::STORYBOARD_READY])->save();

        return $draft->refresh();
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.self::TOKEN];
    }

    public function test_endpoint_is_hidden_without_token_and_rejects_wrong_token(): void
    {
        config(['services.video_editor.token' => null]);
        $this->getJson(self::URL, $this->auth())->assertNotFound();

        config(['services.video_editor.token' => self::TOKEN]);
        $this->getJson(self::URL)->assertUnauthorized();
        $this->getJson(self::URL, ['Authorization' => 'Bearer salah'])->assertUnauthorized();
        // token Hermes tidak membuka jalur editor video
        $this->getJson(self::URL, ['Authorization' => 'Bearer token-hermes-uji-yang-panjangnya-lebih-dari-32-karakter'])->assertUnauthorized();
    }

    public function test_only_approved_video_drafts_with_ready_storyboard_are_listed_and_readable(): void
    {
        $approved = $this->draft();
        $inReview = $this->draft(MarketingDraft::IN_REVIEW);
        $posted = $this->draft(MarketingDraft::POSTED);
        $trend = $this->draft(MarketingDraft::APPROVED, 3, 'trend_report');
        $pending = $this->draft();
        $pending->forceFill(['storyboard_status' => MarketingDraft::STORYBOARD_PENDING])->save();

        $this->getJson(self::URL, $this->auth())->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $approved->public_id);

        $this->getJson(self::URL."/{$approved->public_id}", $this->auth())->assertOk()
            ->assertJsonPath('data.storyboard.hook', 'Hook')
            ->assertJsonPath('data.with_mascot', false)
            ->assertJsonMissingPath('data.creator');
        foreach ([$inReview, $posted, $trend, $pending] as $hidden) {
            $this->getJson(self::URL."/{$hidden->public_id}", $this->auth())->assertNotFound();
        }
    }

    public function test_reference_photos_are_served_only_for_their_approved_draft(): void
    {
        $draft = $this->draft();
        $other = $this->draft();
        $marketing = $this->staff('marketing');
        // foto diunggah saat masih draf, lalu disetujui
        $draft->forceFill(['status' => MarketingDraft::DRAFT])->save();
        app(MarketingDraftService::class)->addReference($draft, UploadedFile::fake()->image('a.jpg', 800, 600), $marketing);
        // unggah foto menandai storyboard "pending" di baris terbaru; refresh dulu agar status siap ikut tersimpan
        $draft->refresh()->forceFill(['status' => MarketingDraft::APPROVED, 'storyboard_status' => MarketingDraft::STORYBOARD_READY])->save();
        $reference = $draft->references()->firstOrFail();

        $url = $this->getJson(self::URL."/{$draft->public_id}", $this->auth())->assertOk()
            ->assertJsonPath('data.references.0.number', 1)->json('data.references.0.url');
        $this->get($url, $this->auth())->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->getJson(self::URL."/{$other->public_id}/references/{$reference->public_id}", $this->auth())->assertNotFound();
        $this->get($url)->assertUnauthorized();
    }

    public function test_reference_limit_follows_storyboard_scene_count_between_6_and_12(): void
    {
        $this->assertSame(6, $this->draft(MarketingDraft::DRAFT, 3)->maxReferences());
        $this->assertSame(9, $this->draft(MarketingDraft::DRAFT, 9)->maxReferences());
        $this->assertSame(12, $this->draft(MarketingDraft::DRAFT, 15)->maxReferences());

        $draft = $this->draft(MarketingDraft::DRAFT, 8);
        $service = app(MarketingDraftService::class);
        $marketing = $this->staff('marketing');
        for ($i = 0; $i < 8; $i++) {
            $service->addReference($draft->refresh(), UploadedFile::fake()->image("{$i}.jpg", 400, 300), $marketing);
            // susun ulang storyboard (Queue::fake) tidak mengosongkan adegan lama, jadi batas tetap 8
        }
        $this->actingAs($marketing)->post("/api/v1/admin/marketing-drafts/{$draft->public_id}/references", ['image' => UploadedFile::fake()->image('x.jpg', 400, 300)], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_marketing_can_turn_mascot_on_and_it_does_not_requeue_storyboard(): void
    {
        $draft = $this->draft(MarketingDraft::DRAFT);
        $marketing = $this->staff('marketing');
        Queue::fake();

        $this->actingAs($marketing)->patchJson("/api/v1/admin/marketing-drafts/{$draft->public_id}", ['type' => 'video_script', 'title' => $draft->title, 'body' => 'Hook: hadiah keluarga.', 'with_mascot' => true])
            ->assertOk()->assertJsonPath('data.with_mascot', true);
        $this->assertTrue($draft->refresh()->with_mascot);
        Queue::assertNothingPushed();

        $this->actingAs($marketing)->patchJson("/api/v1/admin/marketing-drafts/{$draft->public_id}", ['type' => 'video_script', 'title' => $draft->title, 'body' => 'x', 'with_mascot' => 'bukan'])->assertUnprocessable();
    }
}
