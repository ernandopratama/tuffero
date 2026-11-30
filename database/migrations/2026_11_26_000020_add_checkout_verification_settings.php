<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * - notifications.customer_whatsapp_shipped_template: nama template Meta untuk pesan resi, diisi Super Admin.
 * Seeder memakai firstOrCreate, jadi baris ini juga ditambahkan lewat migrasi; insertOrIgnore menjaga nilai yang sudah diatur.
 */
return new class extends Migration
{
    private const KEYS = ['notifications.customer_whatsapp_shipped_template'];

    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            ['key' => self::KEYS[0], 'value' => null, 'type' => 'string', 'group' => 'notifications', 'is_public' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', self::KEYS)->delete();
    }
};
