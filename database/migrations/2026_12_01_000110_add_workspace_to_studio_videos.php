<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-188 tahap 4: ruang kerja Studio Video. Video lama otomatis `tuffero`; `akc` untuk Instagram @alurkisahcerita, terlihat oleh tim AKC,
 * Pemilik, dan Super Admin, tidak pernah oleh akun yang hanya Admin AKC bila ruangnya Tuffero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_videos', function (Blueprint $table) {
            $table->string('workspace', 20)->default('tuffero')->after('id');
            $table->index('workspace');
        });
    }

    public function down(): void
    {
        Schema::table('studio_videos', function (Blueprint $table) {
            $table->dropIndex(['workspace']);
            $table->dropColumn('workspace');
        });
    }
};
