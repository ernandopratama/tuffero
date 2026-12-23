<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\SystemAlert;
use App\Services\BackupService;
use App\Services\SystemHealthService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Backup dan peringatan sistem (SEC-14). Dump, enkripsi, dan restore sungguhan butuh MySQL/MariaDB, gpg, dan tar, jadi diuji
 * manual dengan `backup:run` dan `backup:restore` (hasil di docs/infrastructure/DEPLOYMENT_RUNBOOK.md). Di sini: penjaga keamanan
 * perintah, kartu Kesehatan sistem, peringatan email, dan endpoint health.
 */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->dir = sys_get_temp_dir().'/tuffero-backup-'.bin2hex(random_bytes(4));
        config(['backup.path' => $this->dir]);
        Cache::put(SystemHealthService::SCHEDULER_KEY, time());
        Cache::put(SystemHealthService::QUEUE_KEY, time());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** @param  array<string, mixed>  $status */
    private function writeStatus(array $status): void
    {
        File::ensureDirectoryExists($this->dir);
        file_put_contents($this->dir.'/'.BackupService::STATUS_FILE, json_encode($status));
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function backupCheck(): array
    {
        return collect($this->actingAs($this->staff('super-admin'))->getJson('/api/v1/admin/system-health')->assertOk()->json('data.checks'))->firstWhere('key', 'backup');
    }

    public function test_missing_backup_is_a_problem_outside_local_and_a_warning_in_local(): void
    {
        $this->assertSame('bad', $this->backupCheck()['status']);

        $this->app->detectEnvironment(fn () => 'local');
        $this->assertSame('warn', $this->backupCheck()['status']);
    }

    public function test_fresh_offsite_backup_is_ok_and_local_only_is_a_warning(): void
    {
        $this->writeStatus(['last_success_at' => now()->subHour()->toIso8601String(), 'last_database_at' => now()->subHour()->toIso8601String(), 'last_files_at' => now()->subHours(20)->toIso8601String(), 'last_size_bytes' => 5 * 1048576, 'offsite' => true]);
        $check = $this->backupCheck();
        $this->assertSame('ok', $check['status']);
        $this->assertStringContainsString('5.0 MB', $check['detail']);

        $this->writeStatus(['last_success_at' => now()->subHour()->toIso8601String(), 'last_database_at' => now()->subHour()->toIso8601String(), 'last_files_at' => now()->subHour()->toIso8601String(), 'offsite' => false]);
        $this->assertSame('warn', $this->backupCheck()['status']);
        $this->assertStringContainsString('BACKUP_RCLONE_REMOTE', $this->backupCheck()['detail']);
    }

    public function test_late_database_or_files_backup_is_a_problem(): void
    {
        $this->writeStatus(['last_success_at' => now()->subHours(8)->toIso8601String(), 'last_database_at' => now()->subHours(8)->toIso8601String(), 'last_files_at' => now()->subHours(8)->toIso8601String(), 'offsite' => true]);
        $check = $this->backupCheck();
        $this->assertSame('bad', $check['status']);
        $this->assertStringContainsString('database terakhir', $check['detail']);

        $this->writeStatus(['last_success_at' => now()->subHour()->toIso8601String(), 'last_database_at' => now()->subHour()->toIso8601String(), 'last_files_at' => now()->subHours(30)->toIso8601String(), 'offsite' => true]);
        $check = $this->backupCheck();
        $this->assertSame('bad', $check['status']);
        $this->assertStringContainsString('berkas terakhir', $check['detail']);
    }

    public function test_failure_newer_than_last_success_is_a_problem(): void
    {
        $this->writeStatus(['last_success_at' => now()->subHours(2)->toIso8601String(), 'last_database_at' => now()->subHours(2)->toIso8601String(), 'last_files_at' => now()->subHours(2)->toIso8601String(), 'offsite' => true, 'last_failure_at' => now()->subMinutes(5)->toIso8601String(), 'last_error' => 'mysqldump gagal: Access denied']);

        $check = $this->backupCheck();
        $this->assertSame('bad', $check['status']);
        $this->assertStringContainsString('mysqldump gagal', $check['detail']);
    }

    public function test_only_super_admin_can_read_system_health(): void
    {
        foreach (['store-admin', 'owner', 'customer-service', 'warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->getJson('/api/v1/admin/system-health')->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/admin/system-health')->assertUnauthorized();
    }

    public function test_backup_without_gpg_key_fails_and_records_the_failure(): void
    {
        config(['backup.gpg_public_key' => null]);

        $this->artisan('backup:run')->expectsOutputToContain('BACKUP_GPG_PUBLIC_KEY')->assertExitCode(1);

        $status = app(BackupService::class)->status();
        $this->assertArrayHasKey('last_failure_at', $status);
        $this->assertArrayNotHasKey('last_success_at', $status);
        // Tidak ada folder backup setengah jadi (apalagi dump tanpa enkripsi) yang tertinggal.
        $this->assertSame([], glob($this->dir.'/*-db') ?: []);
    }

    public function test_backup_refuses_a_non_mysql_database(): void
    {
        File::ensureDirectoryExists($this->dir);
        file_put_contents($this->dir.'/key.asc', 'kunci publik uji');
        config(['backup.gpg_public_key' => $this->dir.'/key.asc']);

        $this->artisan('backup:run')->expectsOutputToContain('hanya mendukung MySQL')->assertExitCode(1);
    }

    public function test_restore_never_targets_the_live_database_and_checks_checksums(): void
    {
        $source = $this->dir.'/20261130-000000-db';
        File::ensureDirectoryExists($source);
        file_put_contents($source.'/database.sql.gz.gpg', 'isi terenkripsi');
        file_put_contents($source.'/manifest.json', json_encode(['files' => ['database' => ['name' => 'database.sql.gz.gpg', 'bytes' => 15, 'sha256' => str_repeat('0', 64)]], 'table_counts' => []]));

        $this->artisan('backup:restore', ['manifest' => $source.'/manifest.json', '--database' => config('database.connections.sqlite.database')])
            ->expectsOutputToContain('sama dengan database aktif')->assertExitCode(1);
        $this->artisan('backup:restore', ['manifest' => $source.'/manifest.json', '--database' => 'bad-name;drop'])
            ->expectsOutputToContain('tidak sah')->assertExitCode(1);
        $this->artisan('backup:restore', ['manifest' => $source.'/manifest.json', '--database' => 'tuffero_restore', '--files-to' => storage_path('app/restore')])
            ->expectsOutputToContain('di luar folder storage')->assertExitCode(1);
        $this->artisan('backup:restore', ['manifest' => $source.'/manifest.json', '--database' => 'tuffero_restore'])
            ->expectsOutputToContain('Checksum database tidak cocok')->assertExitCode(1);
        $this->artisan('backup:restore', ['manifest' => $source.'/manifest.json'])
            ->expectsOutputToContain('--database')->assertExitCode(1);
    }

    public function test_system_alert_emails_super_admins_once_per_new_problem(): void
    {
        Notification::fake();
        $admin = $this->staff('super-admin');
        $owner = $this->staff('owner');

        $this->artisan('system:alert')->assertExitCode(0);
        Notification::assertSentTo($admin, SystemAlert::class, fn (SystemAlert $alert, array $channels) => in_array('mail', $channels, true) && str_contains($alert->toMail($admin)->subject, 'Backup'));
        Notification::assertNotSentTo($owner, SystemAlert::class);
        Notification::assertSentTimes(SystemAlert::class, 2);

        // Masalah yang sama tidak dikirim ulang tiap 10 menit.
        $this->artisan('system:alert')->expectsOutputToContain('Tidak ada masalah baru')->assertExitCode(0);
        Notification::assertSentTimes(SystemAlert::class, 2);

        // Pulih lalu kambuh: dikirim lagi.
        $this->writeStatus(['last_success_at' => now()->toIso8601String(), 'last_database_at' => now()->toIso8601String(), 'last_files_at' => now()->toIso8601String(), 'offsite' => true]);
        $this->artisan('system:alert')->assertExitCode(0);
        File::delete($this->dir.'/'.BackupService::STATUS_FILE);
        $this->artisan('system:alert')->assertExitCode(0);
        Notification::assertSentTimes(SystemAlert::class, 4);
    }

    public function test_system_alert_stores_one_bell_entry_per_problem_with_fixed_times(): void
    {
        $admin = $this->staff('super-admin');
        $failedAt = now()->subHours(5);
        $this->writeStatus(['last_failure_at' => $failedAt->toIso8601String(), 'last_error' => 'kunci hilang']);
        config(['logging.channels.single.path' => $this->dir.'/laravel.log']);
        $line = '['.now()->subMinute()->format('Y-m-d H:i:s').'] '.config('app.env').".ERROR: uji\n";
        file_put_contents($this->dir.'/laravel.log', str_repeat($line, 11));

        $this->artisan('system:alert')->assertExitCode(0);

        $items = $admin->notifications()->get()->pluck('data')->keyBy('event');
        $backup = $items['system_alert:backup'];
        $this->assertSame('Sistem bermasalah: Backup', $backup['title']);
        $this->assertStringContainsString($failedAt->copy()->timezone('Asia/Jakarta')->format('H.i').' WIB: kunci hilang', $backup['excerpt']);
        $this->assertStringContainsString('11 galat di log', $items['system_alert:log_errors']['excerpt']);
        $this->assertStringContainsString('Buka storage/logs', $items['system_alert:log_errors']['excerpt']);
        $items->each(fn (array $item) => $this->assertStringNotContainsString('yang lalu', $item['excerpt']));
    }

    public function test_public_health_reports_a_stopped_scheduler_without_details(): void
    {
        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('data.services.scheduler', 'ok');

        Cache::put(SystemHealthService::SCHEDULER_KEY, time() - 20 * 60);
        $response = $this->getJson('/api/v1/health')->assertStatus(503)->assertJsonPath('errors.services.scheduler', 'stale');
        $this->assertStringNotContainsString((string) (time() - 20 * 60), (string) $response->getContent());

        Cache::forget(SystemHealthService::SCHEDULER_KEY);
        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('data.services.scheduler', 'unknown');
    }
}
