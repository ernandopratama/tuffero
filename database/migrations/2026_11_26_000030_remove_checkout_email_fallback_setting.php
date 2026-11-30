<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * D-160: cadangan kode email untuk tamu dihapus; verifikasi tamu hanya lewat OTP WhatsApp. Menghapus baris saklarnya bila
 * sempat dibuat. Kolom orders.customer_verification tidak diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->where('key', 'checkout.email_fallback_enabled')->delete();
    }

    public function down(): void
    {
        // Saklar sengaja tidak dikembalikan: fiturnya sudah dihapus dari kode.
    }
};
