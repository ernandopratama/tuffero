<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-196: Pemilik juga memegang `akc.manage`, supaya bisa membuat video di Studio Video AKC (dan mengelola cerita, riset, metrik AKC).
 * Hanya izin ini yang ditambahkan; izin lain role Pemilik yang sudah diatur ulang di dashboard tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('akc.manage', 'web');
        Role::where('name', 'owner')->where('guard_name', 'web')->first()?->givePermissionTo('akc.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::where('name', 'owner')->where('guard_name', 'web')->first()?->revokePermissionTo('akc.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
