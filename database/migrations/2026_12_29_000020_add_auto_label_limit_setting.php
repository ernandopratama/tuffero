<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** D-294: resi retur terbit otomatis saat pengajuan dikirim bila nilai barangnya sampai batas ini. 0 = selalu menunggu Admin Toko. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'refund.auto_label_max', 'value' => '300000', 'type' => 'int', 'group' => 'refund', 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'refund.auto_label_max')->delete();
    }
};
