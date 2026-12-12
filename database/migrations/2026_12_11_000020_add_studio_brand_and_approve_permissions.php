<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-210: Marketing membuat video brand di Studio Video (`studio.brand`); Pemilik dan Admin Toko menyetujuinya sebelum render final
 * (`studio.approve`). Super Admin memegang keduanya. Hanya izin ini yang ditambahkan; izin lain yang diatur di dashboard tidak disentuh.
 */
return new class extends Migration
{
    private const GRANTS = [
        'studio.brand' => ['marketing', 'super-admin'],
        'studio.approve' => ['owner', 'store-admin', 'super-admin'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::GRANTS as $permission => $roles) {
            Permission::findOrCreate($permission, 'web');
            Role::whereIn('name', $roles)->where('guard_name', 'web')->get()->each->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::whereIn('name', array_keys(self::GRANTS))->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
