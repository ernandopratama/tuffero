<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bahan draf video (4 Des 2026): foto atau video, dan boleh menempel ke satu adegan storyboard. Baris lama tetap foto WebP
 * tanpa adegan, yaitu "Bahan tambahan" (dulu "Foto acuan").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_draft_references', function (Blueprint $table) {
            $table->string('kind', 10)->default('image')->after('path');
            $table->string('mime', 50)->default('image/webp')->after('kind');
            $table->string('original_name', 150)->nullable()->after('mime');
            $table->unsignedBigInteger('size_bytes')->nullable()->after('original_name');
            // Nomor adegan (mulai 1) untuk bahan per adegan; kosong = Bahan tambahan.
            $table->unsignedTinyInteger('scene')->nullable()->after('size_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_draft_references', function (Blueprint $table) {
            $table->dropColumn(['kind', 'mime', 'original_name', 'size_bytes', 'scene']);
        });
    }
};
