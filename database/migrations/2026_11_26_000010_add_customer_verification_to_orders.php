<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda verifikasi pembeli saat checkout, supaya pesan otomatis tahu saluran yang sah.
 * - customer_phone_verified_at: nomor lolos OTP WhatsApp atau berasal dari akun yang nomornya terverifikasi.
 * - customer_verification: whatsapp (tamu, OTP WA) atau account (member). Cadangan email dihapus (D-160).
 * Pesanan lama sengaja dibiarkan NULL (tidak di-backfill): tanpa penanda, WhatsApp tidak dikirim.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('customer_phone_verified_at')->nullable()->after('customer_phone');
            $table->string('customer_verification', 20)->nullable()->after('customer_phone_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['customer_phone_verified_at', 'customer_verification']);
        });
    }
};
