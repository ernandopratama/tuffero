<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bagikan Studio Video (D-183): pembuat video memberi akun admin lain hak lihat atau edit, untuk satu video
 * (`studio_video_id` terisi) atau semua videonya termasuk yang dibuat nanti (`studio_video_id` kosong).
 * `owner_user_id` = pembuat video yang dibagikan; hapus dan mengatur bagikan tetap hanya pembuat (dan Super Admin).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_video_shares', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('studio_video_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('can_edit')->default(false);
            $table->timestamps();

            $table->unique(['owner_user_id', 'user_id', 'studio_video_id']);
            $table->index(['user_id', 'owner_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_video_shares');
    }
};
