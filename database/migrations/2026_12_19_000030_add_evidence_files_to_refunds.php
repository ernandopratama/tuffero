<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** D-244: foto dan video bukti yang diunggah pelanggan di form refund. Isi: daftar {path, mime}; berkasnya di disk privat. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', fn (Blueprint $table) => $table->json('evidence_files')->nullable()->after('evidence_note'));
    }

    public function down(): void
    {
        Schema::table('refunds', fn (Blueprint $table) => $table->dropColumn('evidence_files'));
    }
};
