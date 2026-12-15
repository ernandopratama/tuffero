<?php

namespace Tests\Feature;

use App\Models\SiteVisit;
use App\Models\User;
use App\Notifications\SystemAlert;
use App\Services\ServerMetrics;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** D-213: pemakaian server dari /proc untuk halaman Sistem dan Server. /proc dipalsukan dengan folder sementara. */
class ServerMetricsTest extends TestCase
{
    use RefreshDatabase;

    private string $proc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->proc = sys_get_temp_dir().'/tuffero-proc-'.bin2hex(random_bytes(4));
        mkdir($this->proc);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->proc.'/*') ?: []);
        @rmdir($this->proc);

        parent::tearDown();
    }

    private function fakeProc(): void
    {
        file_put_contents($this->proc.'/stat', "cpu  100 0 100 700 100 0 0 0 0 0\ncpu0 50 0 50 350 50 0 0 0 0 0\ncpu1 50 0 50 350 50 0 0 0 0 0\nintr 1\n");
        file_put_contents($this->proc.'/meminfo', "MemTotal:        4000000 kB\nMemFree:          500000 kB\nMemAvailable:    3000000 kB\nSwapTotal:       1000000 kB\nSwapFree:         750000 kB\n");
        file_put_contents($this->proc.'/loadavg', "0.05 0.10 0.15 1/200 1234\n");
        file_put_contents($this->proc.'/uptime', "90061.50 170000.00\n");
        $this->app->instance(ServerMetrics::class, new ServerMetrics($this->proc));
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** @param  array<string, float>  $values */
    private function row(int $minutesAgo, array $values = []): void
    {
        DB::table('server_metrics')->insert(['recorded_at' => now()->subMinutes($minutesAgo), 'cpu' => 10, 'memory' => 30, 'swap' => null, 'disk' => 20, 'load1' => 0.1, 'load5' => 0.1, 'load15' => 0.1, ...$values]);
    }

    public function test_nothing_is_recorded_without_proc(): void
    {
        $this->app->instance(ServerMetrics::class, new ServerMetrics($this->proc));

        $this->artisan('server:metrics', ['--samples' => 1, '--interval' => 0])->assertSuccessful();

        $this->assertSame(0, DB::table('server_metrics')->count());
        $this->assertNull(Cache::get(ServerMetrics::LIVE_KEY));
    }

    public function test_command_records_a_minute_row_fills_the_live_sample_and_prunes_after_30_days(): void
    {
        $this->fakeProc();
        $this->row(31 * 24 * 60);
        $this->row(29 * 24 * 60);

        $this->artisan('server:metrics', ['--samples' => 2, '--interval' => 0])->assertSuccessful();

        $this->assertSame(2, DB::table('server_metrics')->count(), 'baris 31 hari lalu dipangkas, 29 hari lalu tetap');
        $row = DB::table('server_metrics')->latest('id')->first();
        $this->assertEquals(25, $row->memory, '(4000000 - 3000000) / 4000000');
        $this->assertEquals(25, $row->swap);
        $this->assertEquals(0.15, $row->load15);

        $live = Cache::get(ServerMetrics::LIVE_KEY);
        $this->assertSame(2, $live['cores']);
        $this->assertSame(4000000 * 1024, $live['memory_total']);
        $this->assertSame(90061, $live['uptime']);
        $this->assertIsArray(Cache::get(ServerMetrics::STORAGE_KEY));
    }

    public function test_page_data_is_super_admin_only_and_reports_unavailable_without_a_live_sample(): void
    {
        $this->getJson('/api/v1/admin/server-metrics')->assertUnauthorized();
        foreach (['owner', 'store-admin', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->getJson('/api/v1/admin/server-metrics')->assertForbidden();
        }

        $admin = $this->staff('super-admin');
        $this->actingAs($admin)->getJson('/api/v1/admin/server-metrics?range=1y')->assertUnprocessable();

        $this->actingAs($admin)->getJson('/api/v1/admin/server-metrics')
            ->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.live', null)->assertJsonPath('data.series', []);

        $this->fakeProc();
        $this->artisan('server:metrics', ['--samples' => 1, '--interval' => 0]);
        SiteVisit::query()->insert([
            ['visitor' => 'a', 'type' => 'page', 'path' => '/', 'status' => 200, 'created_at' => now()->subMinute()],
            ['visitor' => 'a', 'type' => 'page', 'path' => '/produk', 'status' => 200, 'created_at' => now()],
            ['visitor' => 'b', 'type' => 'page', 'path' => '/', 'status' => 200, 'created_at' => now()->subMinutes(30)],
        ]);

        $this->actingAs($admin)->getJson('/api/v1/admin/server-metrics')
            ->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.live.cores', 2)
            ->assertJsonCount(1, 'data.series')->assertJsonPath('data.info.online_visitors', 1);
    }

    public function test_long_ranges_are_averaged_into_at_most_120_points(): void
    {
        foreach (range(1, 300) as $i) {
            $this->row($i * 30);
        }

        $series = $this->actingAs($this->staff('super-admin'))->getJson('/api/v1/admin/server-metrics?range=7d')->assertOk()->json('data.series');

        $this->assertLessThanOrEqual(120, count($series));
        $this->assertGreaterThan(60, count($series));
        $this->assertEquals(10, $series[0]['cpu']);

        // 30 hari (dropdown baru): baris 10 hari lalu ikut, tetap paling banyak 120 titik.
        $this->row(10 * 24 * 60, ['cpu' => 50]);
        $month = $this->actingAs($this->staff('super-admin'))->getJson('/api/v1/admin/server-metrics?range=30d')->assertOk()->json('data.series');
        $this->assertLessThanOrEqual(120, count($month));
        $this->assertEquals(50, $month[0]['cpu']);
    }

    public function test_high_cpu_for_10_minutes_turns_bad_and_alerts_super_admin(): void
    {
        Notification::fake();
        $checks = fn () => collect($this->actingAs($this->staff('super-admin'))->getJson('/api/v1/admin/system-health')->assertOk()->json('data.checks'))->keyBy('key');

        foreach (range(1, 4) as $i) {
            $this->row($i, ['cpu' => 95, 'memory' => 85]);
        }
        $this->assertArrayNotHasKey('cpu', $checks()->all(), 'kurang dari 5 menit data: belum dinilai');

        $this->row(5, ['cpu' => 95, 'memory' => 85]);
        $this->assertSame('bad', $checks()['cpu']['status']);
        $this->assertSame('warn', $checks()['memory']['status']);

        $this->artisan('system:alert')->assertSuccessful();
        Notification::assertSentTo(User::role('super-admin')->get(), SystemAlert::class);
    }
}
