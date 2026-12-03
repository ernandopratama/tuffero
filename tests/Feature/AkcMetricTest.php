<?php

namespace Tests\Feature;

use App\Models\AkcStory;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * D-188 tahap 5a: metrik @alurkisahcerita diisi manual. Hanya Admin AKC, Pemilik, dan Super Admin yang melihat; Pemilik tidak mencatat.
 */
class AkcMetricTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/akc/metrics';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function story(string $status): AkcStory
    {
        $story = new AkcStory(['format' => 'reels', 'title' => 'Mercusuar', 'body' => 'Naskah']);
        $story->forceFill(['number' => AkcStory::count() + 1, 'status' => $status, 'posted_at' => $status === AkcStory::POSTED ? now() : null])->save();

        return $story;
    }

    public function test_account_metrics_upsert_per_period(): void
    {
        $author = $this->staff('admin-akc');
        $body = ['period_days' => 7, 'period_end' => '2026-11-30', 'followers_total' => 1200, 'views' => 5400, 'accounts_reached' => null];

        $this->actingAs($author)->postJson(self::URL.'/account', $body)->assertCreated();
        $this->actingAs($author)->postJson(self::URL.'/account', [...$body, 'followers_total' => 1250])->assertCreated();
        $this->assertDatabaseCount('akc_account_metrics', 1);

        $data = $this->actingAs($author)->getJson(self::URL)->assertOk()->json('data');
        $this->assertSame(1250, $data['accounts'][0]['followers_total']);
        $this->assertNull($data['accounts'][0]['accounts_reached']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'akc_metric.account_saved', 'actor_user_id' => $author->id]);

        $this->actingAs($author)->postJson(self::URL.'/account', [...$body, 'period_days' => 14, 'period_end' => now()->addDay()->toDateString(), 'followers_total' => -1])
            ->assertUnprocessable()->assertJsonValidationErrors(['period_days', 'period_end', 'followers_total']);

        $this->actingAs($author)->deleteJson(self::URL.'/account/'.$data['accounts'][0]['id'])->assertOk();
        $this->assertDatabaseCount('akc_account_metrics', 0);
    }

    public function test_story_metrics_only_for_posted_stories_and_instagram_links(): void
    {
        $author = $this->staff('admin-akc');
        $draft = $this->story(AkcStory::DRAFT);
        $posted = $this->story(AkcStory::POSTED);
        $body = ['measured_on' => '2026-11-30', 'post_url' => 'https://www.instagram.com/p/AbC123/', 'views' => 900, 'likes' => 80];

        $this->actingAs($author)->postJson("/api/v1/admin/akc/stories/{$draft->public_id}/metrics", $body)->assertUnprocessable()->assertJsonValidationErrors('story');
        $this->actingAs($author)->postJson("/api/v1/admin/akc/stories/{$posted->public_id}/metrics", [...$body, 'post_url' => 'https://evil.example.com/instagram.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('post_url');
        $this->actingAs($author)->postJson("/api/v1/admin/akc/stories/{$posted->public_id}/metrics", $body)->assertCreated();

        $latest = $this->actingAs($author)->getJson(self::URL)->assertOk()->json('data.stories.0.latest');
        $this->assertSame(900, $latest['views']);
        $this->assertNull($latest['saves']);

        $this->actingAs($author)->deleteJson('/api/v1/admin/akc/story-metrics/'.$latest['id'])->assertOk();
        $this->assertDatabaseCount('akc_story_metrics', 0);
    }

    public function test_access_is_limited_to_akc_owner_and_super_admin(): void
    {
        $owner = $this->staff('owner');
        $this->actingAs($owner)->getJson(self::URL)->assertOk()->assertJsonPath('data.can_record', true);
        // D-196: Pemilik memegang akc.manage, jadi boleh mencatat metrik.
        $this->actingAs($owner)->postJson(self::URL.'/account', ['period_days' => 7, 'period_end' => '2026-11-30', 'followers_total' => 1])->assertCreated();

        $this->actingAs($this->staff('super-admin'))->postJson(self::URL.'/account', ['period_days' => 1, 'period_end' => '2026-11-30', 'followers_total' => 1])->assertCreated();

        foreach (['store-admin', 'customer-service', 'warehouse', 'marketing'] as $role) {
            $user = $this->staff($role);
            $this->actingAs($user)->getJson(self::URL)->assertForbidden();
            $this->actingAs($user)->postJson(self::URL.'/account', ['period_days' => 7, 'period_end' => '2026-11-30', 'followers_total' => 1])->assertForbidden();
        }
    }
}
