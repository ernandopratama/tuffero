<?php

namespace Tests\Feature;

use App\Jobs\AkcWeeklyResearch;
use App\Models\AkcProfile;
use App\Models\AkcResearch;
use App\Models\AkcStory;
use App\Models\MarketingDraft;
use App\Models\Product;
use App\Models\User;
use App\Services\AkcResearchGenerator;
use App\Services\Marketing\MarketingModel;
use App\Services\Marketing\MarketingModelException;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * D-188 tahap 3: riset AI @alurkisahcerita. Prompt hanya memuat profil niche dan judul cerita AKC, tidak pernah data Tuffero;
 * tanpa sumber tidak disimpan; ada rem biaya harian; jadwal mingguan dilewati bila profil kosong.
 */
class AkcResearchTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/akc/research';

    /** @var MarketingModel&object{calls: list<array{system: string, prompt: string, search: bool}>, sources: list<array{title: string, url: string}>, failure: ?MarketingModelException} */
    private MarketingModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        config(['services.anthropic.key' => 'test-key', 'services.anthropic.marketing_enabled' => true]);
        $this->model = new class implements MarketingModel
        {
            public array $calls = [];

            public array $sources = [['title' => 'Tren cerita', 'url' => 'https://example.com/tren']];

            public ?MarketingModelException $failure = null;

            public function generate(string $system, string $prompt, bool $search, array $images = []): array
            {
                $this->calls[] = ['system' => $system, 'prompt' => $prompt, 'search' => $search];
                if ($this->failure) {
                    throw $this->failure;
                }

                return ['text' => "Lima ide misteri minggu ini\n\nIde 1: penjaga mercusuar.", 'sources' => $this->sources];
            }
        };
        $this->app->instance(MarketingModel::class, $this->model);

        AkcProfile::create(['niche' => 'Cerita misteri pendek', 'avoid' => 'Kekerasan grafis']);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    public function test_generates_research_from_akc_data_only(): void
    {
        // Data Tuffero yang tidak boleh ikut terkirim ke model.
        Product::create(['name' => 'Nastar Rahasia Tuffero', 'slug' => 'nastar-rahasia', 'is_published' => true]);
        MarketingDraft::forceCreate(['number' => 1, 'type' => 'video_script', 'title' => 'Draf Marketing Tuffero', 'body' => 'x', 'status' => 'draft', 'origin' => 'manual']);
        $author = $this->staff('admin-akc');
        $this->actingAs($author)->postJson('/api/v1/admin/akc/stories', ['format' => 'reels', 'title' => 'Hantu kos lama', 'body' => 'Naskah'])->assertCreated();

        $this->actingAs($author)->postJson(self::URL, ['brief' => 'Untuk malam Jumat'])->assertCreated()
            ->assertJsonPath('data.items.0.title', 'Lima ide misteri minggu ini')
            ->assertJsonPath('data.items.0.origin', 'manual')
            ->assertJsonPath('data.items.0.sources.0.url', 'https://example.com/tren');

        $call = $this->model->calls[0];
        $this->assertTrue($call['search']);
        $this->assertStringContainsString('Cerita misteri pendek', $call['prompt']);
        $this->assertStringContainsString('Kekerasan grafis', $call['prompt']);
        $this->assertStringContainsString('Hantu kos lama', $call['prompt']);
        $this->assertStringContainsString('Untuk malam Jumat', $call['prompt']);
        foreach (['Tuffero', 'Nastar', 'Draf Marketing'] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase($leak, $call['prompt'].$call['system'], $leak);
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'akc_research.generated', 'actor_user_id' => $author->id]);
    }

    public function test_access_is_limited_to_akc_roles(): void
    {
        $this->actingAs($this->staff('owner'))->getJson(self::URL)->assertOk();
        // D-196: Pemilik memegang akc.manage, jadi boleh meminta riset.
        $this->actingAs($this->staff('owner'))->postJson(self::URL)->assertCreated();
        foreach (['store-admin', 'customer-service', 'warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->getJson(self::URL)->assertForbidden();
        }
        $this->assertCount(1, $this->model->calls);
    }

    public function test_refuses_without_sources_profile_or_quota(): void
    {
        $author = $this->staff('admin-akc');

        $this->model->sources = [];
        $this->actingAs($author)->postJson(self::URL)->assertStatus(503)->assertJsonPath('message', 'Riset tidak menemukan sumber yang bisa dikutip. Coba lagi atau ubah brief.');
        $this->assertDatabaseCount('akc_research', 0);

        AkcProfile::query()->update(['niche' => null]);
        $this->actingAs($author)->postJson(self::URL)->assertStatus(503)->assertJsonPath('message', 'Isi Profil Niche dulu supaya riset punya arah.');

        AkcProfile::query()->update(['niche' => 'Misteri']);
        $this->model->sources = [['title' => 'x', 'url' => 'https://example.com/x']];
        Cache::put('akc-ai:'.now()->toDateString(), AkcResearchGenerator::DAILY_LIMIT, now()->endOfDay());
        $this->actingAs($author)->postJson(self::URL)->assertStatus(503);
        $this->assertDatabaseCount('akc_research', 0);
    }

    public function test_weekly_job_runs_only_with_a_profile_and_notifies_admin_akc(): void
    {
        $author = $this->staff('admin-akc');

        app()->call([new AkcWeeklyResearch, 'handle']);
        $this->assertSame(AkcResearch::SCHEDULED, AkcResearch::sole()->origin);
        $this->assertNull(AkcResearch::sole()->requested_by_user_id);
        $this->assertSame(1, $author->notifications()->count());

        AkcProfile::query()->update(['niche' => null]);
        app()->call([new AkcWeeklyResearch, 'handle']);
        $this->assertCount(1, $this->model->calls);
    }

    public function test_admin_akc_can_delete_research(): void
    {
        $author = $this->staff('admin-akc');
        $id = $this->actingAs($author)->postJson(self::URL)->assertCreated()->json('data.items.0.id');

        $this->actingAs($this->staff('marketing'))->deleteJson(self::URL."/{$id}")->assertForbidden();
        $this->actingAs($author)->deleteJson(self::URL."/{$id}")->assertOk();
        $this->assertSoftDeleted('akc_research', ['public_id' => $id]);
        $this->assertSame(0, AkcStory::count() + AkcResearch::count());
    }
}
