<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * VO Generator (15 Des 2026): gaya naskah di pembuatan dan revisi, data pelajaran AI yang dikelola admin, dan izin
 * `vo_knowledge.manage` untuk Pemilik, Admin Toko, dan Super Admin. Baris lama tetap terbaca: `style` kosong.
 */
return new class extends Migration
{
    private const ROLES = ['owner', 'store-admin', 'super-admin'];

    public function up(): void
    {
        Schema::table('vo_script_generations', function (Blueprint $table) {
            $table->string('style', 16)->nullable()->after('duration_seconds');
        });
        Schema::table('vo_script_revisions', function (Blueprint $table) {
            $table->string('style', 16)->nullable()->after('kind');
        });

        Schema::create('vo_knowledge_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('brand', 16);
            $table->string('kind', 16);
            $table->string('style', 16)->nullable();
            $table->string('title', 120);
            $table->text('body');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['brand', 'kind', 'is_active']);
        });

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::findOrCreate('vo_knowledge.manage', 'web');
            Role::whereIn('name', self::ROLES)->where('guard_name', 'web')->get()->each->givePermissionTo('vo_knowledge.manage');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::where('name', 'vo_knowledge.manage')->where('guard_name', 'web')->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        Schema::dropIfExists('vo_knowledge_items');
        Schema::table('vo_script_revisions', fn (Blueprint $table) => $table->dropColumn('style'));
        Schema::table('vo_script_generations', fn (Blueprint $table) => $table->dropColumn('style'));
    }
};
