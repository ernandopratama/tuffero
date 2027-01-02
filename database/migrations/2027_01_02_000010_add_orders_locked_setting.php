<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** D-304: kunci pemesanan, bawaan mati. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'site.orders_locked', 'value' => '0', 'type' => 'int', 'group' => 'access', 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'site.orders_locked')->delete();
    }
};
