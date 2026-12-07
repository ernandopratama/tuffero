<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 7 Des 2026: Admin Toko juga memegang `search.quick` (Pencarian cepat). Hasil tetap dibatasi izin lihat tiap jenis.
 * Hanya izin ini yang ditambahkan; izin lain Admin Toko yang sudah diatur ulang di dashboard tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('search.quick', 'web');
        Role::where('name', 'store-admin')->where('guard_name', 'web')->first()?->givePermissionTo('search.quick');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::where('name', 'store-admin')->where('guard_name', 'web')->first()?->revokePermissionTo('search.quick');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
