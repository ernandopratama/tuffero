<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aplikasi toko Android dan iPhone tahap A (D-224).
 * - `app_devices`: token push FCM per pemasangan aplikasi, hanya untuk member yang sudah masuk. Dihapus saat logout dari aplikasi,
 *   saat FCM menyatakan token tidak berlaku, dan ikut terhapus bersama akun (FK cascade).
 * - `users.apple_sub` dan `users.apple_refresh_token`: Sign in with Apple. Refresh token dipakai mencabut akses saat akun dihapus.
 * - Saklar `push.store_enabled` (bawaan 0) dibuat di sini supaya deploy tidak bergantung pada SettingSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // ID acak per pemasangan, dibuat aplikasi; satu baris per pemasangan.
            $table->string('installation_id', 64)->unique();
            $table->string('platform', 10);
            // Token FCM bisa lebih dari 255 karakter: keunikan lewat hash SHA-256. Disimpan terenkripsi (cast `encrypted`).
            $table->text('token');
            $table->char('token_hash', 64)->unique();
            $table->string('app_version', 20)->nullable();
            $table->string('locale', 2)->default('id');
            $table->boolean('promo_opt_in')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            // Klaim "sub" token Apple: tetap untuk satu Apple ID per tim developer.
            $table->string('apple_sub', 64)->nullable()->unique()->after('google_id');
            $table->text('apple_refresh_token')->nullable()->after('apple_sub');
        });

        DB::table('settings')->insertOrIgnore([
            'key' => 'push.store_enabled', 'value' => '0', 'type' => 'int', 'group' => 'pwa', 'is_public' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('app_devices');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['apple_sub']);
            $table->dropColumn(['apple_sub', 'apple_refresh_token']);
        });
        DB::table('settings')->where('key', 'push.store_enabled')->delete();
    }
};
