<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-205: logo MLT NEWS bicara di pojok kiri atas video Studio AKC. Bawaan menyala; hanya dipakai untuk ruang `akc`
 * (video Tuffero tidak pernah memakainya walau nilainya true).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_videos', function (Blueprint $table) {
            $table->boolean('mlt_logo')->default(true)->after('narration_language');
        });
    }

    public function down(): void
    {
        Schema::table('studio_videos', function (Blueprint $table) {
            $table->dropColumn('mlt_logo');
        });
    }
};
