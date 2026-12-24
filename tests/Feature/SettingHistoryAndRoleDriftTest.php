<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Kenyamanan Super Admin (D-178): riwayat per pengaturan dan penanda izin role yang berbeda dari bawaan. */
class SettingHistoryAndRoleDriftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, SettingSeeder::class]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['mfa_required' => false, 'mfa_totp_confirmed_at' => now(), 'is_active' => true])->save();
        $user->assignRole($role);

        return $user;
    }

    private function change(string $key, string $old, string $new, User $actor): void
    {
        AuditLog::record('setting.updated', Setting::where('key', $key)->firstOrFail(), ['key' => $key, 'old' => $old, 'new' => $new], $actor->id);
    }

    public function test_history_shows_the_five_latest_changes_of_one_setting(): void
    {
        $admin = $this->user('super-admin');
        foreach (range(1, 7) as $n) {
            $this->change('contact.admin_email', "lama{$n}@tuffero.test", "baru{$n}@tuffero.test", $admin);
        }
        $this->change('reviews.count', '1', '2', $admin);

        $items = $this->actingAs($admin)->getJson('/api/v1/admin/settings/contact.admin_email/history')->assertOk()->json('data.items');

        $this->assertCount(5, $items);
        $this->assertSame(['baru7@tuffero.test', 'baru3@tuffero.test'], [$items[0]['new'], $items[4]['new']]);
        $this->assertSame($admin->name, $items[0]['actor']);
        $this->assertSame(['id', 'actor', 'old', 'new', 'created_at'], array_keys($items[0]));
    }

    public function test_history_needs_audit_access_and_the_matching_setting_group(): void
    {
        $storeAdmin = $this->user('store-admin');
        $url = '/api/v1/admin/settings/contact.admin_email/history';

        // Admin Toko boleh mengubah kontak tetapi tidak punya audit.view; Pemilik punya audit.view tetapi tidak membuka Pengaturan.
        $this->actingAs($storeAdmin)->getJson($url)->assertForbidden();
        $this->actingAs($this->user('owner'))->getJson($url)->assertForbidden();

        $storeAdmin->givePermissionTo('audit.view');
        $this->actingAs($storeAdmin->fresh())->getJson($url)->assertOk();
        $this->actingAs($storeAdmin->fresh())->getJson('/api/v1/admin/settings/checkout.reservation_minutes/history')->assertForbidden();
    }

    public function test_history_never_serves_keys_outside_the_editable_list(): void
    {
        Setting::updateOrCreate(['key' => 'site.lock_password_hash'], ['value' => 'x', 'type' => 'string', 'group' => 'access', 'is_public' => false]);

        $this->actingAs($this->user('super-admin'))->getJson('/api/v1/admin/settings/site.lock_password_hash/history')->assertNotFound();
    }

    public function test_roles_overview_marks_built_in_roles_that_differ_from_the_seeder(): void
    {
        $admin = $this->user('super-admin');
        $drift = fn () => collect($this->actingAs($admin)->getJson('/api/v1/admin/access')->assertOk()->json('data.roles'))->pluck('drift', 'name');
        $none = ['added' => [], 'removed' => []];

        $before = $drift();
        $this->assertSame([$none, $none, $none, $none, $none], $before->only(['owner', 'store-admin', 'customer-service', 'warehouse', 'marketing'])->values()->all());
        $this->assertNull($before['super-admin']);

        Permission::findOrCreate('laporan.khusus', 'web');
        Role::findByName('store-admin', 'web')->givePermissionTo('laporan.khusus')->revokePermissionTo('orders.view');
        Role::findOrCreate('admin-cabang', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $after = $drift();
        $this->assertSame(['added' => ['laporan.khusus'], 'removed' => ['orders.view']], $after['store-admin']);
        $this->assertNull($after['admin-cabang']);

        // Peringatan di halaman harus benar: seeding memang membatalkan kedua perubahan itu.
        $this->seed(RolePermissionSeeder::class);
        $this->assertSame($none, $drift()['store-admin']);
    }

    public function test_a_wrong_format_names_the_format_of_that_setting(): void
    {
        $this->actingAs($this->user('super-admin'));

        foreach ([
            'notifications.customer_whatsapp_paid_template' => ['Tuffero Order-Paid', 'Hanya huruf kecil, angka, dan garis bawah, contoh tuffero_order_paid.'],
            'admin_access.days' => ['1,9', 'Tulis angka hari 1 sampai 7 dipisah koma, contoh 1,2,3,4,5,6.'],
            'contact.whatsapp_number' => ['0812', 'Gunakan format internasional, contoh +6281234567890.'],
        ] as $key => [$value, $message]) {
            $this->patchJson("/api/v1/admin/settings/{$key}", ['value' => $value])->assertUnprocessable()->assertJsonPath('errors.value.0', $message);
        }
    }
}
