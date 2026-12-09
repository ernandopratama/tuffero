<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\SecurityChangeMail;
use App\Notifications\StaffEvent;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Pengawasan (D-176): label dan filter audit, riwayat login staf, peringatan perubahan sensitif. */
class AuditOversightTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Rahasia-Panjang-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, SettingSeeder::class]);
    }

    private function user(?string $role, array $attributes = []): User
    {
        $user = User::factory()->create(['password' => self::PASSWORD, ...$attributes]);
        $user->forceFill(['mfa_required' => false, 'mfa_totp_confirmed_at' => now(), 'is_active' => true])->save();
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    /** Aplikasi tes dipakai ulang antar permintaan: tanpa ini guard bawaan tetap sanctum setelah logout. */
    private function nextRequest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
    }

    public function test_every_fixed_audit_action_has_a_label(): void
    {
        $labels = file_get_contents(resource_path('js/utils/auditActions.js'));
        $missing = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = file_get_contents($file->getPathname());
            preg_match_all("/AuditLog::record\('([a-z_.]+)'/", $code, $record);
            preg_match_all("/AuditLog::saveWithAudit\(.*?'([a-z_]+\.[a-z_]+)'/", $code, $saved);
            foreach ([...$record[1], ...$saved[1]] as $action) {
                if (! str_contains($labels, "'{$action}':")) {
                    $missing[$action] = true;
                }
            }
        }

        $this->assertSame([], array_keys($missing), 'Tambahkan label di resources/js/utils/auditActions.js.');
    }

    public function test_staff_login_and_logout_are_recorded_but_customers_are_not(): void
    {
        $staff = $this->user('store-admin', ['email' => 'staf@tuffero.test']);

        $this->postJson('/api/v1/auth/login', ['login' => 'staf@tuffero.test', 'password' => self::PASSWORD], ['X-Tuffero-Area' => 'admin'])->assertOk();
        $this->postJson('/api/v1/auth/logout', [], ['X-Tuffero-Area' => 'admin'])->assertOk();
        $this->nextRequest();

        $this->assertSame(['auth.login', 'auth.logout'], AuditLog::where('actor_user_id', $staff->id)->orderBy('id')->pluck('action')->all());
        $this->assertArrayHasKey('browser', AuditLog::where('action', 'auth.login')->firstOrFail()->changes);

        $this->user(null, ['email' => 'pelanggan@example.com']);
        $this->postJson('/api/v1/auth/login', ['login' => 'pelanggan@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->nextRequest();
        $this->postJson('/api/v1/auth/login', ['login' => 'staf@tuffero.test', 'password' => 'salah'], ['X-Tuffero-Area' => 'admin'])->assertUnauthorized();

        $this->assertSame(2, AuditLog::whereIn('action', AuditLog::LOGIN_ACTIONS)->count());
    }

    public function test_only_old_login_entries_are_pruned(): void
    {
        $staff = $this->user('owner');
        foreach (['auth.login', 'setting.updated'] as $action) {
            AuditLog::record($action, $staff, actorId: $staff->id)->forceFill(['created_at' => now()->subDays(91)])->save();
        }
        AuditLog::record('auth.login', $staff, actorId: $staff->id)->forceFill(['created_at' => now()->subDays(89)])->save();

        collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'audit-logins:prune')->run(app());

        $this->assertSame(1, AuditLog::where('action', 'auth.login')->count());
        $this->assertSame(1, AuditLog::where('action', 'setting.updated')->count());
    }

    public function test_audit_log_filters_by_wib_date_object_type_and_kind(): void
    {
        $admin = $this->user('super-admin');
        // 20.00 UTC = 03.00 WIB hari berikutnya.
        AuditLog::record('setting.updated', Setting::firstOrFail(), actorId: $admin->id)->forceFill(['created_at' => '2026-11-10 20:00:00'])->save();
        AuditLog::record('auth.login', $admin, actorId: $admin->id)->forceFill(['created_at' => '2026-11-01 02:00:00'])->save();

        $actions = fn (string $query) => collect($this->actingAs($admin)->getJson('/api/v1/admin/audit-logs?'.$query)->assertOk()->json('data.items'))->pluck('action')->all();

        $this->assertSame(['setting.updated'], $actions('from=2026-11-11&to=2026-11-11'));
        $this->assertSame([], $actions('from=2026-11-10&to=2026-11-10'));
        $this->assertSame(['setting.updated'], $actions('type=Setting'));
        $this->assertSame([], $actions('type=TidakAda'));
        $this->assertSame(['auth.login'], $actions('kind=login'));
        $this->assertSame(['setting.updated'], $actions('kind=changes'));
        $this->actingAs($admin)->getJson('/api/v1/admin/audit-logs?from=2026-11-11&to=2026-11-10')->assertJsonValidationErrors('to');
        $this->actingAs($admin)->getJson('/api/v1/admin/audit-logs?type=App%5CModels%5CUser')->assertJsonValidationErrors('type');
        $this->actingAs($this->user('store-admin'))->getJson('/api/v1/admin/audit-logs?kind=login')->assertForbidden();
    }

    public function test_sensitive_changes_alert_active_super_admins_without_values(): void
    {
        Notification::fake();
        $actor = $this->user('super-admin');
        $other = $this->user('super-admin');
        $inactive = $this->user('super-admin');
        $inactive->forceFill(['is_active' => false])->save();
        $owner = $this->user('owner');

        AuditLog::record('setting.updated', Setting::where('key', 'contact.admin_email')->firstOrFail(), ['key' => 'contact.admin_email', 'old' => 'lama@tuffero.test', 'new' => 'baru@tuffero.test'], $actor->id);

        Notification::assertSentTo([$actor, $other], SecurityChangeMail::class);
        Notification::assertSentTo([$actor, $other], StaffEvent::class);
        Notification::assertNotSentTo([$inactive, $owner], SecurityChangeMail::class);
        Notification::assertSentTo($other, SecurityChangeMail::class, function (SecurityChangeMail $mail) use ($other) {
            $text = json_encode($mail->toMail($other)->toArray());

            return str_contains($text, 'contact.admin_email') && ! str_contains($text, 'baru@tuffero.test');
        });
    }

    public function test_routine_actions_do_not_alert(): void
    {
        Notification::fake();
        $admin = $this->user('super-admin');
        $customer = $this->user(null);

        AuditLog::record('auth.login', $admin, actorId: $admin->id);
        AuditLog::record('product.updated', $admin, actorId: $admin->id);
        AuditLog::record('user.updated', $customer, ['is_active' => ['old' => true, 'new' => false]], $admin->id);

        Notification::assertNothingSent();
    }
}
