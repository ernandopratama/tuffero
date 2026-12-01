<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Produksi video dari draf (D-166), aditif:
 * - `video_tool` (staff | lemo | kit3d | veo) dan `video_style` (gaya alat itu, kosong bila alat tidak punya gaya) menggantikan
 *   pilihan `visual_mode` di formulir. `visual_mode` tetap ada dan diisi dari alat (veo = ai, lainnya = team) supaya penyusun
 *   storyboard tidak berubah. Draf lama dipetakan: ai → veo, team → staff.
 * - Hasil final yang disetujui Marketing: path video dan cover di disk privat, siapa dan kapan menyetujui, dan caption dari
 *   Generator Caption.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table) {
            $table->string('video_tool', 20)->default('staff')->after('visual_mode');
            $table->string('video_style', 40)->nullable()->after('video_tool');
            $table->string('final_video_path')->nullable()->after('with_mascot');
            $table->unsignedInteger('final_video_size')->nullable()->after('final_video_path');
            $table->string('final_cover_path')->nullable()->after('final_video_size');
            $table->timestamp('final_uploaded_at')->nullable()->after('final_cover_path');
            $table->foreignId('video_approved_by_user_id')->nullable()->after('final_uploaded_at')->constrained('users')->nullOnDelete();
            $table->timestamp('video_approved_at')->nullable()->after('video_approved_by_user_id');
            $table->foreignId('caption_generation_id')->nullable()->after('video_approved_at')->constrained('caption_generations')->nullOnDelete();
            $table->string('caption_error', 300)->nullable()->after('caption_generation_id');
        });

        DB::table('marketing_drafts')->where('visual_mode', 'ai')->update(['video_tool' => 'veo']);
    }

    public function down(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('caption_generation_id');
            $table->dropConstrainedForeignId('video_approved_by_user_id');
            $table->dropColumn(['video_tool', 'video_style', 'final_video_path', 'final_video_size', 'final_cover_path', 'final_uploaded_at', 'video_approved_at', 'caption_error']);
        });
    }
};
