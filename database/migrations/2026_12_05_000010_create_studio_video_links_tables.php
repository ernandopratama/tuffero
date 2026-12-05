<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link preview Studio Video (5 Des 2026): tautan rahasia berlaku 7 hari untuk menonton video tanpa login dan meninggalkan
 * maksimal 5 komentar anonim (teks + satu gambar WebP). Tim memilih komentar mana yang dijadikan revisi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_video_links', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('studio_video_id')->constrained()->cascadeOnDelete();
            // Hanya hash yang dicari; token terenkripsi disimpan supaya pembuat bisa menyalin link lagi.
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // DATETIME, bukan TIMESTAMP: MariaDB 10.6 memberi TIMESTAMP NOT NULL pertama ON UPDATE CURRENT_TIMESTAMP (lihat f8e5412).
            $table->dateTime('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('studio_video_link_comments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('studio_video_link_id')->constrained()->cascadeOnDelete();
            $table->foreignId('studio_video_id')->constrained()->cascadeOnDelete();
            $table->string('body', 1000);
            $table->string('attachment_path')->nullable();
            // Detik video saat komentar ditulis (opsional) dan versi yang ditonton, supaya tim tahu komentar merujuk ke mana.
            $table->decimal('at_seconds', 7, 2)->nullable();
            $table->string('video_label', 30)->nullable();
            $table->timestamp('used_at')->nullable();
            $table->foreignId('used_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_video_link_comments');
        Schema::dropIfExists('studio_video_links');
    }
};
