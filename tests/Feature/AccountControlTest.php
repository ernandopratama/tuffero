<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityChangeMail;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Kendali akun (D-177): keluarkan staf dari semua perangkat, dan tolak password yang pernah bocor. */
class AccountControlTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Rahasia-Panjang-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
    }

    private function user(?string $role): User
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $user->forceFill(['mfa_required' => true, 'mfa_totp_confirmed_at' => now(), 'is_active' => true])->save();
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function sessionFor(User $user, string $id): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    }

    private function logoutAll(User $actor, User $target)
    {
        return $this->actingAs($actor)->withSession(['mfa_verified_at' => now()->getTimestamp()])
            ->postJson("/api/v1/admin/users/{$target->public_id}/logout-all");
    }

    public function test_super_admin_ends_all_sessions_of_one_staff_account(): void
    {
        $admin = $this->user('super-admin');
        $staff = $this->user('store-admin');
        $other = $this->user('owner');
        $this->sessionFor($staff, 'a');
        $this->sessionFor($staff, 'b');
        $this->sessionFor($other, 'c');
        $staff->createToken('hp');
        $remember = $staff->remember_token;
        config(['session.driver' => 'database']);

        $this->logoutAll($admin, $staff)->assertOk()->assertJsonPath('data.sessions', 2);

        $this->assertSame(['c'], DB::table('sessions')->whereIn('id', ['a', 'b', 'c'])->pluck('id')->all());
        $this->assertSame(0, $staff->tokens()->count());
        $fresh = $staff->fresh();
        $this->assertNotSame($remember, $fresh->remember_token);
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame($admin->id, AuditLog::where('action', 'user.sessions_revoked')->value('actor_user_id'));
        Notification::assertSentTo($admin, SecurityChangeMail::class);
    }

    public function test_logout_all_refuses_self_customers_non_super_admins_and_other_session_drivers(): void
    {
        $admin = $this->user('super-admin');
        $staff = $this->user('store-admin');
        $customer = $this->user(null);

        $this->logoutAll($admin, $staff)->assertJsonValidationErrors('user');

        config(['session.driver' => 'database']);
        $this->logoutAll($admin, $admin)->assertJsonValidationErrors('user');
        $this->logoutAll($admin, $customer)->assertJsonValidationErrors('user');
        $this->logoutAll($this->user('owner'), $staff)->assertForbidden();
        $this->logoutAll($staff, $admin)->assertForbidden();
        $this->assertSame(0, AuditLog::where('action', 'user.sessions_revoked')->count());
    }

    public function test_leaked_password_is_rejected_for_staff_accounts(): void
    {
        $this->app->instance(UncompromisedVerifier::class, new class implements UncompromisedVerifier
        {
            public function verify($data): bool
            {
                return $data['value'] !== 'Password-Bocor-123';
            }
        });
        $admin = $this->user('super-admin');
        $staff = $this->user('store-admin');
        $session = fn () => $this->actingAs($admin)->withSession(['mfa_verified_at' => now()->getTimestamp()]);
        $message = 'Password ini pernah muncul dalam data yang bocor. Pakai password lain.';

        $session()->postJson('/api/v1/admin/users', ['name' => 'Baru', 'email' => 'baru@tuffero.test', 'role' => 'store-admin', 'password' => 'Password-Bocor-123'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', $message);
        $session()->patchJson("/api/v1/admin/users/{$staff->public_id}", ['password' => 'Password-Bocor-123'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', $message);
        $session()->patchJson("/api/v1/admin/users/{$staff->public_id}", ['password' => 'Aman-Sekali-Panjang-77'])->assertOk();
        $this->artisan('admin:create-super-admin', ['email' => 'sa2@tuffero.test', 'name' => 'SA Dua'])
            ->expectsQuestion('Password (minimal 12 karakter, huruf besar, huruf kecil, angka)', 'Password-Bocor-123')
            ->assertExitCode(1);
        $this->assertDatabaseMissing('users', ['email' => 'sa2@tuffero.test']);
    }
}
