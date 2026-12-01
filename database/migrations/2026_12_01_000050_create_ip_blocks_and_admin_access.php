<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-185: blokir IP oleh Super Admin (hanya login, checkout, dan kode WhatsApp) dan batas akses dashboard staf per IP dan jam.
 */
return new class extends Migration
{
    private const SETTINGS = [
        ['key' => 'admin_access.ip_enabled', 'value' => '0', 'type' => 'int'],
        ['key' => 'admin_access.ips', 'value' => null, 'type' => 'string'],
        ['key' => 'admin_access.hours_enabled', 'value' => '0', 'type' => 'int'],
        ['key' => 'admin_access.hours_start', 'value' => '08:00', 'type' => 'string'],
        ['key' => 'admin_access.hours_end', 'value' => '17:00', 'type' => 'string'],
        ['key' => 'admin_access.days', 'value' => '1,2,3,4,5,6', 'type' => 'string'],
    ];

    public function up(): void
    {
        Schema::create('ip_blocks', function (Blueprint $table) {
            $table->id();
            $table->string('ip', 45)->unique();
            $table->string('reason', 255);
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        if (Schema::hasTable('settings')) {
            DB::table('settings')->insertOrIgnore(array_map(fn (array $row) => [...$row, 'group' => 'admin_access', 'is_public' => false, 'created_at' => now(), 'updated_at' => now()], self::SETTINGS));
        }

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $permission = Permission::findOrCreate('security.ip_block', 'web');
            Role::where('name', 'super-admin')->where('guard_name', 'web')->first()?->givePermissionTo($permission);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_blocks');

        if (Schema::hasTable('settings')) {
            DB::table('settings')->whereIn('key', array_column(self::SETTINGS, 'key'))->delete();
        }

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::where('name', 'security.ip_block')->where('guard_name', 'web')->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
