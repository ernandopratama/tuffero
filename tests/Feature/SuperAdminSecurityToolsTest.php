<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\IpBlock;
use App\Models\Setting;
use App\Models\User;
use App\Services\VisitorTracker;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** D-185: blokir IP, batas manual tercatat, sesi aktif staf, batas akses dashboard per IP dan jam. */
class SuperAdminSecurityToolsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Rahasia-Panjang-123';

    private const OTHER_IP = '203.0.113.9';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, SettingSeeder::class]);
    }

    private function user(?string $role): User
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $user->forceFill(['mfa_required' => false, 'mfa_totp_confirmed_at' => now(), 'is_active' => true])->save();
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function setting(string $key, ?string $value): void
    {
        Setting::where('key', $key)->update(['value' => $value]);
    }

    public function test_super_admin_blocks_an_ip_from_login_checkout_and_whatsapp_codes_only(): void
    {
        $admin = $this->user('super-admin');
        $this->actingAs($admin)->postJson('/api/v1/admin/ip-blocks', ['ip' => self::OTHER_IP, 'reason' => 'menebak kode', 'duration' => '7'])->assertCreated();
        $this->assertTrue(AuditLog::where('action', 'ip.blocked')->exists());
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $this->fromIp(self::OTHER_IP)->postJson('/api/v1/auth/login', ['login' => 'x@example.com', 'password' => 'salah'])->assertForbidden()->assertJsonPath('errors.access.0', 'ip_blocked');
        $this->fromIp(self::OTHER_IP)->postJson('/api/v1/checkout', [])->assertForbidden();
        $this->fromIp(self::OTHER_IP)->postJson('/api/v1/phone-otp/send', [])->assertForbidden();
        $this->fromIp(self::OTHER_IP)->postJson('/api/v1/auth/register/send', [])->assertForbidden();
        $this->fromIp(self::OTHER_IP)->get('/')->assertOk();
        // IP lain tidak terpengaruh: login salah tetap 401 biasa.
        $this->fromIp('198.51.100.7')->postJson('/api/v1/auth/login', ['login' => 'x@example.com', 'password' => 'salah'])->assertUnauthorized();
    }

    public function test_block_rules_own_ip_expiry_unblock_and_permission(): void
    {
        $admin = $this->user('super-admin');
        $this->actingAs($admin)->fromIp('127.0.0.1')->postJson('/api/v1/admin/ip-blocks', ['ip' => '127.0.0.1', 'reason' => 'uji', 'duration' => '1'])->assertJsonValidationErrors('ip');
        $this->actingAs($this->user('owner'))->postJson('/api/v1/admin/ip-blocks', ['ip' => self::OTHER_IP, 'reason' => 'uji', 'duration' => '1'])->assertForbidden();

        $expired = IpBlock::create(['ip' => '198.51.100.20', 'reason' => 'lama', 'expires_at' => now()->subMinute()]);
        $this->assertFalse(IpBlock::blocks('198.51.100.20'));

        $id = $this->actingAs($admin)->postJson('/api/v1/admin/ip-blocks', ['ip' => self::OTHER_IP, 'reason' => 'uji', 'duration' => 'permanent'])->json('data.id');
        $this->assertTrue(IpBlock::blocks(self::OTHER_IP));
        $this->actingAs($admin)->getJson('/api/v1/admin/ip-blocks')->assertOk()->assertJsonCount(1, 'data.items');

        $this->actingAs($admin)->deleteJson("/api/v1/admin/ip-blocks/{$id}")->assertOk();
        $this->assertFalse(IpBlock::blocks(self::OTHER_IP));
        $this->assertTrue(AuditLog::where('action', 'ip.unblocked')->exists());
        $this->assertNotNull($expired->fresh());
    }

    public function test_manual_limits_are_recorded(): void
    {
        VisitorTracker::limitHit('whatsapp-code', self::OTHER_IP);
        VisitorTracker::limitHit('whatsapp-code', self::OTHER_IP);

        $row = DB::table('rate_limit_hits')->sole();
        $this->assertSame(['whatsapp-code', self::OTHER_IP, 2], [$row->limiter, $row->ip, (int) $row->hits]);
    }

    public function test_super_admin_lists_and_revokes_staff_sessions_only(): void
    {
        config(['session.driver' => 'database']);
        $admin = $this->user('super-admin');
        $staff = $this->user('store-admin');
        $customer = $this->user(null);
        $agent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36';
        foreach ([[$staff, 'sesi-staf'], [$customer, 'sesi-pelanggan']] as [$user, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => self::OTHER_IP, 'user_agent' => $agent, 'payload' => '', 'last_activity' => now()->timestamp]);
        }

        $items = $this->actingAs($admin)->getJson('/api/v1/admin/staff-sessions')->assertOk()->json('data.items');
        $this->assertSame([$staff->name], array_column($items, 'user'));
        $this->assertSame('Chrome', $items[0]['browser']);
        $this->assertStringNotContainsString('sesi-staf', json_encode($items));

        $this->actingAs($this->user('owner'))->getJson('/api/v1/admin/staff-sessions')->assertForbidden();

        $this->actingAs($admin)->deleteJson('/api/v1/admin/staff-sessions/'.$items[0]['token'])->assertOk();
        $this->assertFalse(DB::table('sessions')->where('id', 'sesi-staf')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'sesi-pelanggan')->exists());
        $this->assertSame($staff->id, AuditLog::where('action', 'user.session_revoked')->value('auditable_id'));
    }

    public function test_dashboard_ip_allowlist_applies_to_staff_but_never_super_admin(): void
    {
        $this->setting('admin_access.ips', '10.0.0.0/24, 192.0.2.5');
        $this->setting('admin_access.ip_enabled', '1');
        $staff = $this->user('store-admin');

        $this->actingAs($staff)->fromIp(self::OTHER_IP)->getJson('/api/v1/admin/dashboard')->assertForbidden()->assertJsonPath('errors.access.0', 'ip');
        $this->actingAs($staff)->fromIp('10.0.0.44')->getJson('/api/v1/admin/dashboard')->assertOk();
        $this->actingAs($this->user('super-admin'))->fromIp(self::OTHER_IP)->getJson('/api/v1/admin/dashboard')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $this->fromIp(self::OTHER_IP)->postJson('/api/v1/auth/login', ['login' => $staff->email, 'password' => self::PASSWORD], ['X-Tuffero-Area' => 'admin'])->assertForbidden();
        $customer = $this->user(null);
        $this->fromIp(self::OTHER_IP)->postJson('/api/v1/auth/login', ['login' => $customer->email, 'password' => self::PASSWORD])->assertOk();
    }

    public function test_dashboard_working_hours_including_overnight_shift(): void
    {
        $this->setting('admin_access.hours_enabled', '1');
        $staff = $this->user('customer-service');

        // Minggu 10:00 WIB: hari 7 tidak termasuk bawaan 1-6.
        $this->travelTo(CarbonImmutable::parse('2026-12-06 10:00', 'Asia/Jakarta'));
        $this->actingAs($staff)->getJson('/api/v1/admin/dashboard')->assertForbidden()->assertJsonPath('errors.access.0', 'hours');

        // Senin 09:00 WIB, jam 08:00-17:00.
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00', 'Asia/Jakarta'));
        // Sesi lama melewati batas tidak aktif (D-205); pengguna nyata masuk lagi, jadi mulai sesi baru.
        $this->flushSession();
        $this->actingAs($staff)->getJson('/api/v1/admin/dashboard')->assertOk();

        // Shift malam 22:00-06:00: Senin 23:30 boleh, Senin 12:00 tidak.
        $this->setting('admin_access.hours_start', '22:00');
        $this->setting('admin_access.hours_end', '06:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-07 23:30', 'Asia/Jakarta'));
        // Sesi lama melewati batas tidak aktif (D-205); pengguna nyata masuk lagi, jadi mulai sesi baru.
        $this->flushSession();
        $this->actingAs($staff)->getJson('/api/v1/admin/dashboard')->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Asia/Jakarta'));
        $this->actingAs($staff)->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    public function test_settings_validate_ip_list_and_require_it_before_enabling(): void
    {
        $admin = $this->user('super-admin');

        $this->actingAs($admin)->patchJson('/api/v1/admin/settings/admin_access.ip_enabled', ['value' => 1])->assertJsonValidationErrors('value');
        $this->actingAs($admin)->patchJson('/api/v1/admin/settings/admin_access.ips', ['value' => '10.0.0.1, bukan-ip, 10.0.0.0/99'])->assertJsonValidationErrors('value');
        $this->actingAs($admin)->patchJson('/api/v1/admin/settings/admin_access.ips', ['value' => '10.0.0.1, 2001:db8::/32'])->assertOk();
        $this->actingAs($admin)->patchJson('/api/v1/admin/settings/admin_access.ip_enabled', ['value' => 1])->assertOk();
        $this->actingAs($admin)->patchJson('/api/v1/admin/settings/admin_access.days', ['value' => '1,8'])->assertJsonValidationErrors('value');
        $this->actingAs($this->user('store-admin'))->patchJson('/api/v1/admin/settings/admin_access.hours_enabled', ['value' => 1])->assertForbidden();
    }
}
