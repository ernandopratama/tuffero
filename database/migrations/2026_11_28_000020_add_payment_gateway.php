<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saklar gateway pembayaran Midtrans/DOKU (D-169). Hanya menambah kolom dan satu pengaturan; kolom Midtrans lama tidak diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Gateway yang dipakai saat pembayaran pesanan ini dibuat; tidak berubah walau saklar dipindah.
            $table->string('payment_gateway', 10)->nullable()->after('snap_token');
            $table->string('payment_url', 500)->nullable()->after('payment_gateway');
            // Request-Id saat membuat pembayaran DOKU; dibutuhkan API pembatalan DOKU.
            $table->string('payment_request_id', 64)->nullable()->after('payment_url');
        });

        DB::table('orders')->whereNotNull('snap_token')->update(['payment_gateway' => 'midtrans']);

        if (! DB::table('settings')->where('key', 'payment.gateway')->exists()) {
            DB::table('settings')->insert([
                'key' => 'payment.gateway', 'value' => 'midtrans', 'type' => 'string', 'group' => 'payment', 'is_public' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'payment.gateway')->delete();

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['payment_gateway', 'payment_url', 'payment_request_id']);
        });
    }
};
