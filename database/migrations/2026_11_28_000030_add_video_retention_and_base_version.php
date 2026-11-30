<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-170: penyimpanan video tidak menumpuk dan versi bisa dikembalikan.
 * - `video_base_version` (draf dan studio): versi preview yang sedang dipilih sebagai dasar revisi atau final (null = versi terakhir).
 * - `final_deleted_at`: video final dan cover dihapus otomatis 60 hari setelah diunggah; caption tetap.
 * - `assets_purge_notified_at` (studio): pemberitahuan H-2 sebelum bahan dihapus 7 hari setelah final.
 * - `marketing_video_jobs.base_version`: versi dasar yang dipakai pekerja untuk revisi atau final.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['marketing_drafts', 'studio_videos'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->unsignedInteger('video_base_version')->nullable()->after('video_approved_at');
                $table->timestamp('final_deleted_at')->nullable()->after('final_uploaded_at');
            });
        }
        Schema::table('studio_videos', function (Blueprint $table) {
            $table->timestamp('assets_purge_notified_at')->nullable()->after('final_deleted_at');
        });
        Schema::table('marketing_video_jobs', function (Blueprint $table) {
            $table->unsignedInteger('base_version')->nullable()->after('version');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_video_jobs', fn (Blueprint $table) => $table->dropColumn('base_version'));
        Schema::table('studio_videos', fn (Blueprint $table) => $table->dropColumn('assets_purge_notified_at'));
        foreach (['marketing_drafts', 'studio_videos'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->dropColumn(['video_base_version', 'final_deleted_at']));
        }
    }
};
