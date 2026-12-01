<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bahan Studio Video (D-168): foto, video, PDF, atau catatan teks yang diunggah Pemilik/Super Admin untuk satu Studio Video.
 * Laptop editor mengunduhnya ke folder kerja (`refs/`) saat mengerjakan video. Berkas di disk privat `local` di bawah
 * `studio-videos/{id}/bahan/`, jadi ikut terhapus saat Studio Video dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_video_assets', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('studio_video_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10); // image, video, document, text
            $table->string('original_name', 150);
            $table->string('path');
            $table->string('mime', 60);
            $table->unsignedBigInteger('size_bytes');
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_video_assets');
    }
};
