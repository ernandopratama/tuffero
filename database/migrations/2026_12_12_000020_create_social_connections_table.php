<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Koneksi API resmi akun media sosial Tuffero (OQ-31, D-216): satu baris per platform (Instagram, TikTok). Token akses
     * dan refresh disimpan terenkripsi (cast `encrypted`, kunci APP_KEY) dan tidak pernah dikirim ke browser. Aditif.
     */
    public function up(): void
    {
        Schema::create('social_connections', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('platform', 20)->unique();
            $table->string('account_id', 100);
            $table->string('username', 100)->nullable();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('refresh_expires_at')->nullable();
            $table->string('scopes', 255)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->foreignId('connected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_connections');
    }
};
