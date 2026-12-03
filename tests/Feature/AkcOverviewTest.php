<?php

namespace Tests\Feature;

use App\Models\AkcStory;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * D-188: Ringkasan AKC memakai bentuk data Ringkasan Tuffero. Pemilik juga melihat cerita AKC yang menunggu di ringkasannya sendiri.
 */
class AkcOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/akc/overview';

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

    private function story(string $status, string $title = 'Mercusuar'): AkcStory
    {
        $story = new AkcStory(['format' => 'reels', 'title' => $title, 'body' => 'Naskah']);
        $story->forceFill([
            'number' => AkcStory::count() + 1, 'status' => $status, 'review_note' => $status === AkcStory::REJECTED ? 'Akhirnya kurang jelas' : null,
            'submitted_at' => now(), 'posted_at' => $status === AkcStory::POSTED ? now() : null,
        ])->save();

        return $story;
    }

    public function test_author_sees_counts_lists_and_what_needs_doing(): void
    {
        $this->story(AkcStory::DRAFT);
        $this->story(AkcStory::IN_REVIEW);
        $this->story(AkcStory::REJECTED, 'Rumah kosong');
        $this->story(AkcStory::POSTED);

        $data = $this->actingAs($this->staff('admin-akc'))->getJson(self::URL)->assertOk()->json('data');

        $this->assertSame([1, 1, 0, 1], array_column($data['kpis'], 'value'));
        $this->assertSame(['akc_revise', 'akc_research', 'akc_posted'], array_column($data['lists'], 'key'));
        $this->assertSame('Catatan: Akhirnya kurang jelas', $data['lists'][0]['rows'][0]['subtitle']);
        $this->assertSame('Cerita diposting', $data['chart']['title']);
        $this->assertCount(8, $data['chart']['labels']);
        $this->assertStringContainsString('1 cerita ditolak perlu direvisi', $data['summary']);
        $this->assertStringContainsString('Profil Niche belum diisi', $data['summary']);
    }

    public function test_followers_chart_starts_at_first_record_and_has_no_total(): void
    {
        $author = $this->staff('admin-akc');
        $this->actingAs($author)->postJson('/api/v1/admin/akc/metrics/account', ['period_days' => 7, 'period_end' => now('Asia/Jakarta')->toDateString(), 'followers_total' => 1250])->assertCreated();

        $chart = $this->actingAs($author)->getJson(self::URL)->assertOk()->json('data.chart');
        $this->assertSame('Followers @alurkisahcerita', $chart['title']);
        $this->assertTrue($chart['no_total']);
        $this->assertSame([1250], $chart['series'][0]['values']);

        $this->assertSame('Followers @alurkisahcerita', $this->actingAs($this->staff('owner'))->getJson(self::URL)->json('data.chart.title'));
    }

    public function test_approver_gets_review_queue_and_others_are_forbidden(): void
    {
        $this->story(AkcStory::IN_REVIEW);

        $data = $this->actingAs($this->staff('owner'))->getJson(self::URL)->assertOk()->json('data');
        $this->assertSame(['akc_review_queue', 'akc_revise', 'akc_research', 'akc_posted'], array_column($data['lists'], 'key'));
        $this->assertSame(['status' => 'in_review'], $data['lists'][0]['rows'][0]['query']);

        foreach (['store-admin', 'customer-service', 'warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->getJson(self::URL)->assertForbidden();
        }
    }

    public function test_owner_dashboard_shows_akc_stories_waiting(): void
    {
        $this->story(AkcStory::IN_REVIEW, 'Jembatan tua');

        $data = $this->actingAs($this->staff('owner'))->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');
        $queue = collect($data['lists'])->firstWhere('key', 'akc_review_queue');
        $this->assertSame('#1 Jembatan tua', $queue['rows'][0]['title']);
        $this->assertContains('1 cerita AKC menunggu persetujuan', array_column($data['attention'], 'text'));

        $marketing = $this->actingAs($this->staff('marketing'))->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');
        $this->assertNull(collect($marketing['lists'])->firstWhere('key', 'akc_review_queue'));
        $this->assertNotContains('1 cerita AKC menunggu persetujuan', array_column($marketing['attention'], 'text'));
    }
}
