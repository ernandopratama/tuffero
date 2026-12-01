<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-188: role `admin-akc` dan izin modul Alur Kisah Cerita (Instagram @alurkisahcerita). Admin AKC hanya memegang izin `akc.*`,
 * tanpa izin Tuffero apa pun. Pemilik melihat, memutuskan cerita, dan melihat metrik; Super Admin memegang semua izin.
 * Izin baru saja yang diberikan; izin lain role yang sudah diatur ulang di dashboard tidak disentuh.
 */
return new class extends Migration
{
    private const GRANTS = [
        'admin-akc' => ['akc.view', 'akc.manage', 'akc.metrics'],
        'owner' => ['akc.view', 'akc.approve', 'akc.metrics'],
        'super-admin' => ['akc.view', 'akc.manage', 'akc.approve', 'akc.metrics'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::GRANTS['super-admin'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::findOrCreate('admin-akc', 'web');
        foreach (self::GRANTS as $role => $permissions) {
            Role::where('name', $role)->where('guard_name', 'web')->first()?->givePermissionTo($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        // Role dihapus hanya bila belum dipakai akun mana pun, supaya akun Admin AKC tidak kehilangan role diam-diam.
        $role = Role::where('name', 'admin-akc')->where('guard_name', 'web')->first();
        if ($role && $role->users()->doesntExist()) {
            $role->delete();
        }
        Permission::whereIn('name', self::GRANTS['super-admin'])->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
