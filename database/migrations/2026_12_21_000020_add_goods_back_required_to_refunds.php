<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-246: barang rusak, salah kirim, dan tidak layak konsumsi wajib dikirim balik sebelum dana atau produk pengganti diproses.
 * Ditandai saat pengajuan dibuat, supaya klaim lama (sebelum aturan ini) tidak ikut terkunci. Bawaan false untuk data lama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->boolean('goods_back_required')->default(false)->after('customer_choice');
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn('goods_back_required');
        });
    }
};
