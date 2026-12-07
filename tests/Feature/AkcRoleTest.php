<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * D-188 tahap 1: role Admin AKC hanya memegang izin `akc.*` dan tidak bisa membuka data Tuffero apa pun.
 */
class AkcRoleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Rute milik akun sendiri (approvals hanya pengajuan sendiri, D-186), dashboard (diuji terpisah), atau Studio Video yang
     * disaring per ruang kerja (hanya video AKC, diuji di AkcStudioVideoTest). Bukan data Tuffero.
     */
    private const OWN_ACCOUNT = ['/api/v1/admin/dashboard', '/api/v1/admin/notifications', '/api/v1/admin/push', '/api/v1/admin/access', '/api/v1/admin/approvals', '/api/v1/admin/studio-videos'];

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

    public function test_admin_akc_holds_only_akc_permissions(): void
    {
        $permissions = $this->staff('admin-akc')->getAllPermissions()->pluck('name')->sort()->values()->all();

        $this->assertSame(['akc.manage', 'akc.metrics', 'akc.view'], $permissions);
    }

    public function test_owner_sees_and_decides_but_marketing_gets_nothing(): void
    {
        $owner = $this->staff('owner');
        $this->assertTrue($owner->can('akc.view') && $owner->can('akc.approve') && $owner->can('akc.metrics'));
        // D-196: Pemilik juga mengelola AKC.
        $this->assertTrue($owner->can('akc.manage'));

        $this->assertTrue($this->staff('super-admin')->can('akc.manage'));

        foreach (['store-admin', 'customer-service', 'warehouse', 'marketing'] as $role) {
            $names = $this->staff($role)->getAllPermissions()->pluck('name');
            $this->assertFalse($names->contains(fn (string $name) => str_starts_with($name, 'akc.')), $role);
        }
    }

    public function test_admin_akc_is_forbidden_from_every_tuffero_admin_list(): void
    {
        $user = $this->staff('admin-akc');

        // Semua rute GET admin tanpa parameter, baik dijaga middleware izin maupun dicek di controller, kecuali milik akun sendiri.
        $uris = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('GET', $route->methods(), true) && str_starts_with($route->uri(), 'api/v1/admin/') && ! str_contains($route->uri(), '{'))
            ->map(fn ($route) => '/'.$route->uri())
            ->reject(fn (string $uri) => in_array($uri, self::OWN_ACCOUNT, true) || str_starts_with($uri, '/api/v1/admin/akc') || str_starts_with($uri, '/api/v1/admin/profile'))
            ->values();

        $this->assertNotEmpty($uris);
        $open = $uris->reject(fn (string $uri) => $this->actingAs($user)->getJson($uri)->status() === 403)->values()->all();
        $this->assertSame([], $open);
    }

    public function test_dashboard_returns_no_tuffero_data_for_admin_akc(): void
    {
        $data = $this->actingAs($this->staff('admin-akc'))->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

        $this->assertSame('admin-akc', $data['role']);
        foreach (['attention', 'kpis', 'lists', 'service_stats', 'business_stats'] as $key) {
            $this->assertSame([], $data[$key], $key);
        }
        $this->assertNull($data['chart']);
        $this->assertNull($data['gauge']);
    }
}
