<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\RoleService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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

    public function test_never_into_another_super_admin(): void
    {
        $this->login($this->staff('super-admin'));
        $this->fresh()->postJson("/api/v1/admin/users/{$this->staff('super-admin')->public_id}/impersonate")->assertStatus(422);
    }
}
