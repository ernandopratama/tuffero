<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Metrik konten dari API resmi TikTok (D-248): `source` membedakan catatan manual dan API; `saves` boleh kosong karena
     * Display API TikTok tidak memberi angka disimpan (kosong = tidak tersedia, bukan 0). Baris lama tetap `manual`.
     */
    public function up(): void
    {
        Schema::table('marketing_draft_metrics', function (Blueprint $table) {
            $table->string('source', 20)->default('manual')->after('measured_on');
            $table->unsignedBigInteger('saves')->nullable()->change();
        });
    }

    public function down(): void
    {
        // `saves` sengaja tetap boleh kosong: mengembalikannya wajib butuh mengarang angka untuk catatan API.
        Schema::table('marketing_draft_metrics', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
