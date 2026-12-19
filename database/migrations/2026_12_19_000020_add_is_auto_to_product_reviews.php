<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Penilaian bintang 5 otomatis 3 hari setelah pesanan Selesai (D-241). `is_auto` = belum dikonfirmasi pelanggan, jadi tidak tampil di toko.
 * `reviews.auto_since` mencatat waktu rilis: hanya pesanan yang Selesai sesudahnya yang diproses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_reviews', function (Blueprint $table) {
            $table->boolean('is_auto')->default(false)->after('is_published');
        });

        DB::table('settings')->insertOrIgnore([
            'key' => 'reviews.auto_since', 'value' => now()->toDateTimeString(), 'type' => 'string', 'group' => 'system', 'is_public' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Penilaian yang belum dikonfirmasi bukan ulasan pembeli; tanpa kolom penanda baris itu akan terbaca sebagai ulasan asli yang disembunyikan.
        DB::table('product_reviews')->where('is_auto', true)->delete();
        DB::table('settings')->where('key', 'reviews.auto_since')->delete();

        Schema::table('product_reviews', function (Blueprint $table) {
            $table->dropColumn('is_auto');
        });
    }
};
