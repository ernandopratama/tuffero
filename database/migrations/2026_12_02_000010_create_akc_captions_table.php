<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-188: riwayat Generator Caption @alurkisahcerita. Tabel sendiri (bukan `caption_generations`) supaya data AKC tidak bercampur
 * dengan data marketing Tuffero. Hasilnya teks untuk disalin atau dipasang ke cerita yang masih bisa disunting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('akc_captions', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            // Cerita sumber bila dipilih; tetap tersimpan walau ceritanya dihapus.
            $table->foreignId('akc_story_id')->nullable()->constrained('akc_stories')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('format', 20);
            $table->text('brief');
            $table->json('captions');
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('akc_captions');
    }
};
