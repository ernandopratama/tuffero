<?php

namespace Tests\Feature;

use App\Models\AkcProfile;
use App\Models\AkcStory;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\User;
use App\Services\AkcResearchGenerator;
use App\Services\Marketing\MarketingModel;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * D-188: Generator Caption @alurkisahcerita. Prompt hanya Profil Niche dan brief AKC (tanpa aturan brand atau produk Tuffero),
 * kuota dipakai bersama Riset AI AKC, "Pakai di cerita" hanya untuk cerita Draf atau Ditolak, dan role lain tidak bisa masuk.
 */
class AkcCaptionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/akc/captions';

    /** @var MarketingModel&object{calls: list<array{system: string, prompt: string, search: bool}>} */
    private MarketingModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        config(['services.anthropic.key' => 'test-key', 'services.anthropic.marketing_enabled' => true]);
        $this->model = new class implements MarketingModel
        {
            public array $calls = [];

            public function generate(string $system, string $prompt, bool $search, array $images = []): array
            {
                $this->calls[] = ['system' => $system, 'prompt' => $prompt, 'search' => $search];

                return ['text' => '{"captions": ["Satu", "Dua", "'.str_repeat('a', 3000).'"]}', 'sources' => []];
            }
        };
        $this->app->instance(MarketingModel::class, $this->model);

        AkcProfile::create(['niche' => 'Cerita misteri pendek', 'tone' => 'Mencekam', 'avoid' => 'Kekerasan grafis']);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function story(User $author, string $title = 'Hantu kos lama'): string
    {
        return $this->actingAs($author)->postJson('/api/v1/admin/akc/stories', ['format' => 'reels', 'title' => $title, 'body' => 'Naskah cerita'])->assertCreated()->json('data.id');
    }

    public function test_generates_from_akc_profile_only_and_limits_length_per_format(): void
    {
        Product::create(['name' => 'Nastar Rahasia Tuffero', 'slug' => 'nastar-rahasia', 'is_published' => true]);
        $author = $this->staff('admin-akc');
        $story = $this->story($author);

        $response = $this->actingAs($author)->postJson(self::URL, ['story' => $story, 'format' => 'reels', 'brief' => 'Hantu kos lama, ketukan tengah malam'])->assertCreated()
            ->assertJsonPath('data.story.id', $story)
            ->assertJsonPath('data.captions.0', 'Satu');
        $this->assertSame(600, mb_strlen($response->json('data.captions.2')));

        $call = $this->model->calls[0];
        $this->assertFalse($call['search']);
        $this->assertStringContainsString('Cerita misteri pendek', $call['prompt']);
        $this->assertStringContainsString('Kekerasan grafis', $call['prompt']);
        $this->assertStringNotContainsString('Tuffero', $call['system'].$call['prompt']);
        $this->assertStringNotContainsString('Nastar', $call['system'].$call['prompt']);
        $this->assertSame(1, AuditLog::where('action', 'akc_caption.generated')->count());

        $long = $this->actingAs($author)->postJson(self::URL, ['format' => 'long_caption', 'brief' => 'Cerita panjang tentang mercusuar'])->assertCreated();
        $this->assertSame(2200, mb_strlen($long->json('data.captions.2')));
        $this->assertNull($long->json('data.story'));

        $this->actingAs($author)->getJson(self::URL)->assertOk()->assertJsonCount(2, 'data.items')->assertJsonPath('data.stories.0.id', $story);
    }

    public function test_shares_the_daily_quota_with_research_and_needs_a_profile(): void
    {
        $author = $this->staff('admin-akc');

        Cache::put('akc-ai:'.now()->toDateString(), AkcResearchGenerator::DAILY_LIMIT, now()->endOfDay());
        $this->actingAs($author)->postJson(self::URL, ['format' => 'reels', 'brief' => 'Cerita misteri malam Jumat'])->assertStatus(503)
            ->assertJsonPath('message', 'Batas AI Alur Kisah Cerita hari ini sudah tercapai. Coba lagi besok.');
        $this->actingAs($author)->postJson('/api/v1/admin/akc/research')->assertStatus(503);

        Cache::flush();
        AkcProfile::query()->update(['niche' => null]);
        $this->actingAs($author)->postJson(self::URL, ['format' => 'reels', 'brief' => 'Cerita misteri malam Jumat'])->assertStatus(503);
        $this->assertSame([], $this->model->calls);
        $this->assertDatabaseCount('akc_captions', 0);
    }

    public function test_apply_only_to_draft_or_rejected_stories(): void
    {
        $author = $this->staff('admin-akc');
        $story = $this->story($author);
        $caption = $this->actingAs($author)->postJson(self::URL, ['story' => $story, 'format' => 'reels', 'brief' => 'Hantu kos lama'])->json('data.id');

        $this->actingAs($author)->postJson(self::URL."/{$caption}/apply", ['story' => $story, 'index' => 1])->assertOk()->assertJsonPath('data.caption', 'Dua');
        $this->assertSame('Dua', AkcStory::sole()->caption);
        $this->assertSame(1, AuditLog::where('action', 'akc_story.updated')->count());
        $this->actingAs($author)->postJson(self::URL."/{$caption}/apply", ['story' => $story, 'index' => 3])->assertUnprocessable();

        $this->actingAs($author)->postJson("/api/v1/admin/akc/stories/{$story}/move", ['action' => 'submit'])->assertOk();
        $this->actingAs($author)->postJson(self::URL."/{$caption}/apply", ['story' => $story, 'index' => 0])->assertUnprocessable();
        $this->assertSame('Dua', AkcStory::sole()->caption);
    }

    public function test_only_akc_roles_can_use_it(): void
    {
        $author = $this->staff('admin-akc');
        $caption = $this->actingAs($author)->postJson(self::URL, ['format' => 'reels', 'brief' => 'Cerita misteri malam Jumat'])->json('data.id');

        // D-196: Pemilik memegang akc.manage, jadi boleh membuat dan menghapus juga.
        $owner = $this->staff('owner');
        $this->actingAs($owner)->getJson(self::URL)->assertOk();
        $own = $this->actingAs($owner)->postJson(self::URL, ['format' => 'reels', 'brief' => 'Cerita misteri malam Jumat'])->assertCreated()->json('data.id');
        $this->actingAs($owner)->deleteJson(self::URL."/{$own}")->assertOk();

        foreach (['marketing', 'customer-service'] as $role) {
            $this->actingAs($this->staff($role))->getJson(self::URL)->assertForbidden();
        }

        $this->actingAs($author)->deleteJson(self::URL."/{$caption}")->assertOk();
        $this->assertDatabaseCount('akc_captions', 0);
        $this->assertSame(2, AuditLog::where('action', 'akc_caption.deleted')->count());
    }
}
