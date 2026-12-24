<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** D-277: Admin Toko atau Super Admin memilih resi retur dijemput kurir (bawaan) atau diantar pelanggan ke drop point. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_returns', function (Blueprint $table) {
            $table->string('collection_method', 10)->default('pickup')->after('courier_label');
        });
    }

    public function down(): void
    {
        Schema::table('refund_returns', fn (Blueprint $table) => $table->dropColumn('collection_method'));
    }
};
