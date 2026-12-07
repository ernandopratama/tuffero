<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Web Push untuk aplikasi Tuffero Admin (D-202): satu baris per perangkat staf yang mengaktifkan notifikasi.
 * Saklar `push.admin_enabled` ikut dibuat di sini (bawaan 0), jadi deploy tidak bergantung pada SettingSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Endpoint bisa lebih dari 255 karakter, jadi keunikan dijaga lewat hash SHA-256-nya.
            $table->text('endpoint');
            $table->char('endpoint_hash', 64)->unique();
            // Kunci dari browser untuk mengenkripsi isi push; disimpan terenkripsi (cast `encrypted`).
            $table->text('public_key');
            $table->text('auth_token');
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        DB::table('settings')->insertOrIgnore([
            'key' => 'push.admin_enabled', 'value' => '0', 'type' => 'int', 'group' => 'pwa', 'is_public' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
        DB::table('settings')->where('key', 'push.admin_enabled')->delete();
    }
};
