<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foto bukti terima dari kurir (D-234): daftar path berkas WebP di disk privat `local`, diisi FetchDeliveryProof setelah
 * paket Biteship berstatus delivered. Null = belum diambil atau kurir tidak mengirim foto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->json('delivery_proofs')->nullable()->after('delivered_at');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', fn (Blueprint $table) => $table->dropColumn('delivery_proofs'));
    }
};
