<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\RoleService;
use App\Support\SessionLimits;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * D-205: batas login per role (tidak aktif dan maksimal sejak login), dibekukan saat login, diatur Super Admin di halaman Role.
 */
class SessionLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Rahasia-Uji-123';

    protected function setUp(): void
    {
        parent::setUp();
        // phpunit.xml mematikan batas untuk tes lain yang memajukan waktu; di sini justru yang diuji.
        config(['session.enforce_limits' => true]);
        $this->seed(DatabaseSeeder::class);
        RoleService::fillPublicIds();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['password' => Hash::make(self::PASSWORD), 'mfa_required' => false, 'mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function role(string $name): Role
    {
        return Role::where(['name' => $name, 'guard_name' => 'web'])->firstOrFail();
    }

    private function login(User $user): void
    {
        // Staf masuk dan memakai dashboard lewat sesi admin (D-207).
        if ($user->roles()->exists()) {
            $this->withHeader('X-Tuffero-Area', 'admin');
        }

        $this->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => self::PASSWORD])->assertOk();
    }

    private function setLimits(string $role, int $idle, int $max): void
    {
        $this->role($role)->forceFill(['session_idle_minutes' => $idle, 'session_max_minutes' => $max])->save();
    }

    public function test_super_admin_sets_role_limits_with_password_and_audit(): void
    {
        $admin = $this->staff('super-admin');
        $role = $this->role('store-admin');

        $this->actingAs($admin)->patchJson("/api/v1/admin/roles/{$role->public_id}/session-limits", ['password' => self::PASSWORD, 'idle_minutes' => 30, 'max_minutes' => 43200])->assertOk();

        $this->assertSame(['idle' => 30, 'max' => 43200], SessionLimits::forRole($role->fresh()));
        $this->assertTrue(AuditLog::where('action', 'role.session_limits')->exists());
        $listed = collect($this->actingAs($admin)->getJson('/api/v1/admin/access')->json('data.roles'))->firstWhere('name', 'store-admin');
        $this->assertSame(['idle' => 30, 'max' => 43200], $listed['session']);
    }

    public function test_invalid_values_and_non_super_admin_are_rejected(): void
    {
        $admin = $this->staff('super-admin');
        $role = $this->role('store-admin');
        $url = "/api/v1/admin/roles/{$role->public_id}/session-limits";

        $this->actingAs($admin)->patchJson($url, ['password' => self::PASSWORD, 'idle_minutes' => 999, 'max_minutes' => 720])->assertUnprocessable()->assertJsonValidationErrors('idle_minutes');
        $this->actingAs($admin)->patchJson($url, ['password' => self::PASSWORD, 'idle_minutes' => 720, 'max_minutes' => 60])->assertUnprocessable()->assertJsonValidationErrors('max_minutes');
        $this->actingAs($admin)->patchJson($url, ['password' => 'salah', 'idle_minutes' => 30, 'max_minutes' => 720])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->actingAs($this->staff('owner'))->patchJson($url, ['password' => self::PASSWORD, 'idle_minutes' => 30, 'max_minutes' => 720])->assertForbidden();

        $this->assertSame(['idle' => SessionLimits::IDLE_DEFAULT, 'max' => SessionLimits::MAX_DEFAULT], SessionLimits::forRole($role->fresh()));
    }

    public function test_super_admin_max_stays_one_week_but_idle_is_adjustable(): void
    {
        $admin = $this->staff('super-admin');
        $role = $this->role('super-admin');

        $this->actingAs($admin)->patchJson("/api/v1/admin/roles/{$role->public_id}/session-limits", ['password' => self::PASSWORD, 'idle_minutes' => 60, 'max_minutes' => 43200])->assertOk();

        $this->assertSame(['idle' => 60, 'max' => SessionLimits::SUPER_ADMIN_MAX], SessionLimits::forRole($role->fresh()));
    }

    public function test_idle_limit_logs_staff_out_and_background_polling_is_not_activity(): void
    {
        $this->setLimits('store-admin', 30, 720);
        $user = $this->staff('store-admin');
        $this->login($user);

        $this->travel(20)->minutes();
        $this->getJson('/api/v1/admin/notifications')->assertOk();
        $this->getJson('/api/v1/auth/session')->assertOk()->assertJsonPath('data.idle_seconds_left', 600);

        $this->travel(11)->minutes();
        $this->getJson('/api/v1/auth/session')->assertUnauthorized()->assertJsonPath('errors.session.0', 'idle');
        $this->assertTrue(AuditLog::where('action', 'auth.session_expired')->where('actor_user_id', $user->id)->exists());
        // Guard Sanctum menyimpan akun antar-permintaan di dalam satu tes; di server tiap permintaan mulai baru.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/user')->assertUnauthorized();
    }

    public function test_keep_signed_in_extends_idle_but_not_max(): void
    {
        $this->setLimits('store-admin', 15, 60);
        $this->login($this->staff('store-admin'));

        foreach (range(1, 4) as $step) {
            $this->travel(12)->minutes();
            $this->postJson('/api/v1/auth/session')->assertOk();
        }
        // Lewat 60 menit sejak login, padahal baru 13 menit tidak aktif: batas maksimal tidak ikut diperpanjang.
        $this->travel(13)->minutes();
        $this->getJson('/api/v1/auth/user')->assertUnauthorized()->assertJsonPath('errors.session.0', 'max');
    }

    public function test_new_limits_apply_only_from_the_next_login(): void
    {
        $user = $this->staff('store-admin');
        $this->login($user);
        $this->setLimits('store-admin', 15, 60);

        $this->travel(100)->minutes();
        $this->getJson('/api/v1/auth/user')->assertOk();
    }

    public function test_default_limits_keep_staff_signed_in_for_one_week(): void
    {
        // D-223: bawaan 1 minggu tidak aktif dan 1 minggu sejak login, jadi staf cukup login seminggu sekali.
        $this->login($this->staff('store-admin'));

        $this->travel(6)->days();
        $this->getJson('/api/v1/auth/user')->assertOk();

        $this->travel(24 * 60 + 1)->minutes();
        $this->getJson('/api/v1/auth/user')->assertUnauthorized()->assertJsonPath('errors.session.0', 'max');
    }

    public function test_session_from_before_this_feature_uses_the_default_idle(): void
    {
        $this->withHeader('X-Tuffero-Area', 'admin')->actingAs($this->staff('store-admin'))->getJson('/api/v1/auth/user')->assertOk();

        $this->travel(SessionLimits::IDLE_DEFAULT + 1)->minutes();
        $this->getJson('/api/v1/auth/user')->assertUnauthorized();
    }

    public function test_customer_keeps_the_old_idle_limit_without_a_maximum(): void
    {
        $customer = User::factory()->create(['password' => Hash::make(self::PASSWORD), 'mfa_required' => false]);
        $this->login($customer);

        foreach (range(1, 10) as $step) {
            $this->travel(110)->minutes();
            $this->getJson('/api/v1/auth/user')->assertOk();
        }

        $this->travel(config('session.customer_idle_minutes') + 1)->minutes();
        $this->getJson('/api/v1/auth/user')->assertUnauthorized();
    }
}
