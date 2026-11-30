<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pilihan per draf video: tampilkan maskot Tuffero di video hasil edit atau tidak (D-163).
 * Bawaan false, jadi draf lama tetap tanpa maskot. Tidak memengaruhi storyboard; hanya dibaca editor video.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table) {
            $table->boolean('with_mascot')->default(false)->after('visual_mode');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table) {
            $table->dropColumn('with_mascot');
        });
    }
};
