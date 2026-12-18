<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audio video Studio (18 Des 2026), alat Rekaman staf dan Veo: detik mulai lagu (lewati intro lambat) dan suasana latar
 * bawaan semua adegan. Diisikan ke storyboard pekerja bila pekerja tidak mengisinya; per adegan tetap bisa diubah sebelum disetujui.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_videos', function (Blueprint $table) {
            $table->decimal('musik_mulai', 4, 1)->nullable()->after('narration_text');
            $table->string('suasana', 60)->nullable()->after('musik_mulai');
        });
    }

    public function down(): void
    {
        Schema::table('studio_videos', function (Blueprint $table) {
            $table->dropColumn(['musik_mulai', 'suasana']);
        });
    }
};
