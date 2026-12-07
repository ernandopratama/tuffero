<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-202: riset tren punya izin sendiri `marketing_trends.manage` (buat, ubah, setujui, hapus, dan lihat yang belum disetujui).
 * Marketing pemegang utamanya; Admin Toko dan Super Admin sebagai supervisor. Hanya izin ini yang ditambahkan; izin lain yang
 * sudah diatur ulang di dashboard tidak disentuh.
 */
return new class extends Migration
{
    private const ROLES = ['marketing', 'store-admin', 'super-admin'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('marketing_trends.manage', 'web');
        Role::whereIn('name', self::ROLES)->where('guard_name', 'web')->get()->each->givePermissionTo('marketing_trends.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Riset tren tidak lagi diajukan ke Pemilik: yang masih menunggu keputusan kembali menjadi draf untuk disetujui Marketing.
        if (Schema::hasTable('marketing_drafts')) {
            DB::table('marketing_drafts')->where('type', 'trend_report')->where('status', 'in_review')->update(['status' => 'draft', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::where('name', 'marketing_trends.manage')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
