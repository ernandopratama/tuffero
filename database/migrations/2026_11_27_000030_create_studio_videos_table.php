<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio Video (D-167): video bebas milik Pemilik dan Super Admin, tidak harus tentang Tuffero. Isian: prompt bebas, alat, gaya,
 * narasi dan bahasanya, serta platform untuk caption. Produksi memakai antrean yang sama dengan draf Marketing
 * (`marketing_video_jobs.studio_video_id`), jadi pekerja, preview, revisi, dan final sama. Caption studio ditandai `studio` supaya
 * tidak tampil di riwayat Generator Caption Marketing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_videos', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('title', 150);
            $table->text('prompt');
            $table->string('video_tool', 10);
            $table->string('video_style', 40)->nullable();
            $table->boolean('narration')->default(true);
            $table->string('narration_language', 5)->default('id');
            $table->string('platform', 20)->default('instagram');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('final_video_path')->nullable();
            $table->unsignedInteger('final_video_size')->nullable();
            $table->string('final_cover_path')->nullable();
            $table->timestamp('final_uploaded_at')->nullable();
            $table->foreignId('video_approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('video_approved_at')->nullable();
            $table->foreignId('caption_generation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('caption_error', 300)->nullable();
            $table->timestamps();

            $table->index('created_at');
        });

        Schema::table('marketing_video_jobs', function (Blueprint $table) {
            $table->foreignId('marketing_draft_id')->nullable()->change();
            $table->foreignId('studio_video_id')->nullable()->after('marketing_draft_id')->constrained()->cascadeOnDelete();
            $table->unique(['studio_video_id', 'version']);
        });

        Schema::table('caption_generations', function (Blueprint $table) {
            $table->boolean('studio')->default(false)->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('caption_generations', fn (Blueprint $table) => $table->dropColumn('studio'));
        Schema::table('marketing_video_jobs', function (Blueprint $table) {
            $table->dropUnique(['studio_video_id', 'version']);
            $table->dropConstrainedForeignId('studio_video_id');
        });
        Schema::dropIfExists('studio_videos');
    }
};
