<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Draf video Marketing (D-182):
 * - `narration`: false = video tanpa narasi (teks layar + musik); draf lama tetap bernarasi.
 * - Lampiran acuan revisi memakai tabel bahan Studio: satu baris milik tepat satu Studio Video ATAU satu draf.
 * - `assets_purge_notified_at`: pemberitahuan sebelum lampiran dihapus otomatis (masa simpan bahan, D-170).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table) {
            $table->boolean('narration')->default(true)->after('voice');
            $table->timestamp('assets_purge_notified_at')->nullable();
        });
        Schema::table('studio_video_assets', function (Blueprint $table) {
            $table->foreignId('studio_video_id')->nullable()->change();
            $table->foreignId('marketing_draft_id')->nullable()->after('studio_video_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // Lampiran draf tidak punya Studio Video; dihapus dulu supaya kolom bisa kembali wajib.
        DB::table('studio_video_assets')->whereNull('studio_video_id')->delete();
        Schema::table('studio_video_assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marketing_draft_id');
            $table->foreignId('studio_video_id')->nullable(false)->change();
        });
        Schema::table('marketing_drafts', function (Blueprint $table) {
            $table->dropColumn(['narration', 'assets_purge_notified_at']);
        });
    }
};
