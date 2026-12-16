<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HPP (modal barang) per varian (D-230).
 * - `product_variants.cost_price`: HPP per satuan dalam rupiah, diisi Admin Toko. Kosong = belum diisi (bukan nol).
 * - `order_items.unit_cost_snapshot`: salinan HPP saat checkout, seperti `unit_price`, supaya laba pesanan lama tidak berubah
 *   saat HPP diubah. Pesanan sebelum migrasi ini tetap kosong (HPP belum diketahui).
 * Hanya menambah kolom nullable; tidak ada data yang diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->unsignedInteger('cost_price')->nullable()->after('compare_at_price');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('unit_cost_snapshot')->nullable()->after('unit_price');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('unit_cost_snapshot');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('cost_price');
        });
    }
};
