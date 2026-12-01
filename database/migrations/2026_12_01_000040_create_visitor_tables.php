<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-184: statistik pengunjung toko tanpa cookie. Kunjungan mentah (90 hari), rekap harian (selamanya), batas akses yang terlewati
 * (14 hari, IP asli untuk diblokir di Cloudflare), dan keranjang pelanggan yang sedang masuk (untuk daftar keranjang ditinggal).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_visits', function (Blueprint $table) {
            $table->id();
            // Hash IP + browser + garam harian acak (bukan IP); berganti tiap hari, jadi pengunjung tidak bisa dilacak antarhari.
            $table->char('visitor', 16);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // page = halaman dibuka; cart_add dan order = peristiwa corong yang dicatat server.
            $table->string('type', 10);
            $table->string('kind', 12)->nullable();
            $table->string('path', 255)->nullable();
            // SKU produk untuk halaman produk.
            $table->string('ref', 64)->nullable();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('status')->default(200);
            $table->string('source', 12)->nullable();
            $table->string('referrer_host', 100)->nullable();
            $table->string('utm_source', 50)->nullable();
            $table->string('utm_campaign', 100)->nullable();
            $table->string('device', 8)->nullable();
            $table->char('locale', 2)->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['type', 'created_at']);
        });

        Schema::create('site_visit_daily', function (Blueprint $table) {
            $table->date('date');
            $table->string('metric', 20);
            $table->string('dim', 191)->default('');
            $table->unsignedInteger('value')->default(0);
            $table->unique(['date', 'metric', 'dim']);
        });

        Schema::create('rate_limit_hits', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('limiter', 60);
            $table->string('ip', 45);
            $table->unsignedInteger('hits')->default(0);
            $table->timestamp('last_at')->nullable();
            $table->unique(['date', 'limiter', 'ip']);
        });

        Schema::create('cart_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('items');
            $table->unsignedSmallInteger('item_count');
            $table->unsignedBigInteger('value');
            $table->timestamps();
            $table->index('updated_at');
        });

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $permission = Permission::findOrCreate('visitors.view', 'web');
            foreach (['super-admin', 'owner', 'store-admin'] as $name) {
                Role::where('name', $name)->where('guard_name', 'web')->first()?->givePermissionTo($permission);
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_snapshots');
        Schema::dropIfExists('rate_limit_hits');
        Schema::dropIfExists('site_visit_daily');
        Schema::dropIfExists('site_visits');

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::where('name', 'visitors.view')->where('guard_name', 'web')->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
