<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pilihan suara narasi (D-177): kunci dari `config('marketing.voices')` (velora, satria, aoede, achird). Kosong = suara bawaan
 * (`marketing.voice_default`). Laptop editor menerjemahkan kunci ke penyedia, voice ID, dan model lewat brand.json.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['studio_videos', 'marketing_drafts'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('voice', 20)->nullable()->after('video_style'));
        }
    }

    public function down(): void
    {
        foreach (['studio_videos', 'marketing_drafts'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('voice'));
        }
    }
};
