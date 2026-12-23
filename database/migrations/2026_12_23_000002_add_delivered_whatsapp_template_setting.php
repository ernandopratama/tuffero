<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** D-264: nama template Meta untuk pesan pesanan sampai. Kosong = tamu menerima email; diisi Super Admin setelah template APPROVED. */
return new class extends Migration
{
    private const KEY = 'notifications.customer_whatsapp_delivered_template';

    public function up(): void
    {
        DB::table('settings')->insertOrIgnore(['key' => self::KEY, 'value' => null, 'type' => 'string', 'group' => 'notifications', 'is_public' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', self::KEY)->delete();
    }
};
