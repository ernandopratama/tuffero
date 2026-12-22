<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-246: refund per barang lewat Refund API Midtrans (kartu, QRIS, GoPay, ShopeePay), sama seperti pembatalan (D-138 tahap 4).
 * Hasil percobaan per pengajuan (`done` atau `failed`; null = belum dicoba). `auto_refund_error` hanya pesan singkat dari Midtrans,
 * tanpa data pelanggan atau rahasia. Saklar `refund.auto_refund_enabled` mulai mati.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->string('auto_refund_status', 16)->nullable()->after('refunded_at');
            $table->string('auto_refund_error', 190)->nullable()->after('auto_refund_status');
            $table->dateTime('auto_refund_at')->nullable()->after('auto_refund_error');
        });

        DB::table('settings')->insertOrIgnore([
            'key' => 'refund.auto_refund_enabled', 'value' => '0', 'type' => 'int', 'group' => 'refund', 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn(['auto_refund_status', 'auto_refund_error', 'auto_refund_at']);
        });
        DB::table('settings')->where('key', 'refund.auto_refund_enabled')->delete();
    }
};
