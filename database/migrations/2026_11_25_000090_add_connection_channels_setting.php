<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Saklar WhatsApp lama digantikan master koneksi. Saklar yang pernah diubah Super Admin dipertahankan (nyala menjadi `both`,
        // mati menjadi `email`); yang masih bawaan, atau lingkungan baru, mengikuti APP_ENV (`auto`).
        $old = DB::table('settings')->where('key', 'notifications.customer_whatsapp_enabled')->first(['value', 'updated_by_user_id']);
        $value = match (true) {
            $old === null || ($old->value !== '1' && $old->updated_by_user_id === null) => 'auto',
            $old->value === '1' => 'both',
            default => 'email',
        };

        if (! DB::table('settings')->where('key', 'connection.channels')->exists()) {
            DB::table('settings')->insert([
                'key' => 'connection.channels', 'value' => $value, 'type' => 'string', 'group' => 'connection', 'is_public' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('settings')->where('key', 'notifications.customer_whatsapp_enabled')->delete();
    }

    public function down(): void
    {
        $mode = DB::table('settings')->where('key', 'connection.channels')->value('value');

        if (! DB::table('settings')->where('key', 'notifications.customer_whatsapp_enabled')->exists()) {
            DB::table('settings')->insert([
                'key' => 'notifications.customer_whatsapp_enabled', 'value' => in_array($mode, ['both', 'whatsapp'], true) ? '1' : '0', 'type' => 'int',
                'group' => 'notifications', 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('settings')->where('key', 'connection.channels')->delete();
    }
};
