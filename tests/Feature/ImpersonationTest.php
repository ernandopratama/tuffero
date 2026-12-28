<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\RoleService;
use App\Services\SessionService;
use App\Services\UserManagementService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * D-285: Super Admin masuk sebagai staf lain, dengan jejak di audit log.
 */
class ImpersonationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Rahasia-Uji-123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.enforce_limits' => true]);
        $this->seed(DatabaseSeeder::class);
        RoleService::fillPublicIds();
        $this->withHeader('X-Tuffero-Area', 'admin')->withHeader('Referer', config('app.url'));
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['password' => Hash::make(self::PASSWORD), 'mfa_required' => false, 'mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function login(User $user): void
    {
        $this->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => self::PASSWORD])->assertOk();
    }

    /** Guard di tes menyimpan akun antarpermintaan; di produksi tiap permintaan membacanya dari sesi. */
    private function fresh(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    public function test_super_admin_enters_staff_account_and_returns(): void
    {
        $admin = $this->staff('super-admin');
        $staff = $this->staff('warehouse');
        $this->login($admin);

        $this->fresh()->postJson("/api/v1/admin/users/{$staff->public_id}/impersonate")->assertOk();
        $this->fresh()->getJson('/api/v1/auth/user')->assertOk()
            ->assertJsonPath('data.user.id', $staff->public_id)->assertJsonPath('data.user.impersonator', $admin->name);
        $this->fresh()->getJson('/api/v1/admin/dashboard')->assertOk()->assertJsonPath('data.role', 'warehouse');
        // Izin mengikuti staf, dan profil staf tidak bisa diubah.
        $this->fresh()->getJson('/api/v1/admin/users')->assertForbidden();
        $this->fresh()->putJson('/api/v1/admin/profile/password', [])->assertForbidden();

        $log = AuditLog::record('uji.aksi', $staff, [], $staff->id);
        $this->assertSame($admin->id, $log->impersonator_user_id);

        $this->fresh()->postJson('/api/v1/auth/impersonate/stop')->assertOk();
        $this->fresh()->getJson('/api/v1/auth/user')->assertJsonPath('data.user.id', $admin->public_id)->assertJsonPath('data.user.impersonator', null);
        $this->assertNull(AuditLog::record('uji.aksi', $staff, [], $admin->id)->impersonator_user_id);
        $this->assertSame(['auth.impersonate_start', 'uji.aksi', 'auth.impersonate_stop'],
            AuditLog::whereIn('action', ['auth.impersonate_start', 'uji.aksi', 'auth.impersonate_stop'])->orderBy('id')->limit(3)->pluck('action')->all());
    }

    public function test_only_super_admin_and_never_into_another_super_admin(): void
    {
        $owner = $this->staff('owner');
        $staff = $this->staff('warehouse');
        $this->login($owner);
        $this->fresh()->postJson("/api/v1/admin/users/{$staff->public_id}/impersonate")->assertForbidden();
        $this->fresh()->postJson('/api/v1/auth/impersonate/stop')->assertForbidden();
    }

    public function test_super_admin_without_mfa_cannot_enter(): void
    {
        $admin = $this->staff('super-admin');
        $admin->forceFill(['mfa_totp_confirmed_at' => null])->save();
        $this->login($admin);
        $this->fresh()->postJson("/api/v1/admin/users/{$this->staff('warehouse')->public_id}/impersonate")->assertForbidden();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'auth.impersonate_start']);
    }

    public function test_profile_and_sessions_are_locked_on_every_route(): void
    {
        $admin = $this->staff('super-admin');
        $staff = $this->staff('owner');
        $this->login($admin);
        $this->fresh()->postJson("/api/v1/admin/users/{$staff->public_id}/impersonate")->assertOk();

        $message = 'Tidak bisa dilakukan saat masuk sebagai staf. Kembali ke akun Super Admin dulu.';
        $this->fresh()->patchJson('/api/v1/account/profile', ['name' => 'Nama Lain'])->assertForbidden()->assertJsonPath('message', $message);
        $this->fresh()->putJson('/api/v1/account/profile/password', [])->assertForbidden()->assertJsonPath('message', $message);
        $this->fresh()->putJson('/api/v1/app/devices', [])->assertForbidden()->assertJsonPath('message', $message);
        $this->fresh()->deleteJson('/api/v1/admin/staff-sessions/'.str_repeat('a', 32))->assertForbidden()->assertJsonPath('message', $message);
        $this->assertSame($staff->name, $staff->fresh()->name);
    }

    #[DataProvider('revocations')]
    public function test_staff_session_ends_when_super_admin_access_is_revoked(\Closure $revoke): void
    {
        $admin = $this->staff('super-admin');
        $this->login($admin);
        $this->fresh()->postJson("/api/v1/admin/users/{$this->staff('warehouse')->public_id}/impersonate")->assertOk();
        $this->fresh()->getJson('/api/v1/admin/dashboard')->assertOk();

        $revoke($admin->fresh(), $this->staff('super-admin'));

        $this->fresh()->postJson('/api/v1/auth/impersonate/stop')->assertUnauthorized();
        $this->fresh()->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
    }

    /** @return array<string, array{\Closure}> */
    public static function revocations(): array
    {
        // Pencabutan sesi hanya jalan dengan driver database; sesi tes sendiri tetap di driver array.
        $database = function (\Closure $revoke): void {
            config(['session.driver' => 'database']);
            $revoke();
            config(['session.driver' => 'array']);
        };

        return [
            'dinonaktifkan' => [fn (User $admin, User $other) => app(UserManagementService::class)->update($admin, ['is_active' => false], $other)],
            'turun role' => [fn (User $admin, User $other) => app(UserManagementService::class)->update($admin, ['role' => 'warehouse'], $other)],
            'ganti password' => [fn (User $admin, User $other) => app(UserManagementService::class)->update($admin, ['password' => 'Sandi-Baru-456'], $other)],
            'dikeluarkan dari semua perangkat' => [fn (User $admin, User $other) => $database(fn () => app(UserManagementService::class)->logoutEverywhere($admin, $other))],
            'keluar dari perangkat lain' => [fn (User $admin) => $database(fn () => app(SessionService::class)->revokeOthers($admin, 'sesi-lain'))],
        ];
    }

    public function test_never_into_another_super_admin(): void
    {
        $this->login($this->staff('super-admin'));
        $this->fresh()->postJson("/api/v1/admin/users/{$this->staff('super-admin')->public_id}/impersonate")->assertStatus(422);
    }
}
