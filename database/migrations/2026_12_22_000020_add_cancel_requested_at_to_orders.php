<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * cancel_requested_at: pembatalan pesanan belum dibayar yang menunggu gateway, dicoba ulang tiap menit oleh orders:expire.
 * payment_attempt: berapa kali metode bayar diganti; order_id Midtrans memakai akhiran -2, -3, dst.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('cancel_requested_at')->nullable()->after('cancelled_at');
            $table->unsignedTinyInteger('payment_attempt')->default(0)->after('snap_token');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['cancel_requested_at', 'payment_attempt']);
        });
    }
};
