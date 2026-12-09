<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-205: batas login per role, dalam menit. Null berarti bawaan (App\Support\SessionLimits): tidak aktif 2 jam, maksimal 12 jam.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('permission.table_names.roles'), function (Blueprint $table) {
            $table->unsignedSmallInteger('session_idle_minutes')->nullable()->after('label');
            $table->unsignedInteger('session_max_minutes')->nullable()->after('session_idle_minutes');
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table(config('permission.table_names.roles'), fn (Blueprint $table) => $table->dropColumn(['session_idle_minutes', 'session_max_minutes']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
