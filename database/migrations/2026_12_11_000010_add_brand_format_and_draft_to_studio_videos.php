<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-210: Studio Video jadi satu tempat produksi video. `brand` (tuffero/king-abdi) menandai video brand yang dibuat tim Marketing dan
 * wajib disetujui Pemilik, Admin Toko, atau Super Admin sebelum render final; null = video bebas Pemilik/Super Admin seperti D-167.
 * `aspect_ratio` 9:16 atau 1:1, `narration_text` teks narasi persis dari tim (dipakai juga untuk subtitle suara VO unggahan),
 * `marketing_draft_id` draf skrip video asal (pintu dari Draf Konten), satu video per draf.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_videos', function (Blueprint $table) {
            $table->string('brand', 20)->nullable()->after('workspace');
            $table->string('aspect_ratio', 5)->default('9:16')->after('platform');
            $table->text('narration_text')->nullable()->after('narration_language');
            $table->foreignId('marketing_draft_id')->nullable()->unique()->after('brand')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('studio_videos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marketing_draft_id');
            $table->dropColumn(['brand', 'aspect_ratio', 'narration_text']);
        });
    }
};
