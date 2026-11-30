<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nama template WhatsApp pesan otomatis (D-157, D-159, D-160). Keduanya sudah APPROVED di WABA yang dipakai `.env` (30 Nov 2026).
 * Hanya mengisi yang masih kosong: nama yang sudah diatur Super Admin tidak ditimpa. Sengaja tanpa audit log: migrasi ikut jalan
 * di setiap database tes, dan perubahan ini sudah tercatat oleh berkas migrasi itu sendiri.
 */
return new class extends Migration
{
    private const NAMES = [
        'notifications.customer_whatsapp_template' => 'tuffero_order_update',
        'notifications.customer_whatsapp_shipped_template' => 'tuffero_order_shipped',
    ];

    public function up(): void
    {
        foreach (self::NAMES as $key => $name) {
            DB::table('settings')->where('key', $key)->where(fn ($q) => $q->whereNull('value')->orWhere('value', ''))
                ->update(['value' => $name, 'updated_at' => now()]);
        }
    }

    /** Hanya mengosongkan nilai yang masih sama dengan isian migrasi ini. */
    public function down(): void
    {
        foreach (self::NAMES as $key => $name) {
            DB::table('settings')->where('key', $key)->where('value', $name)->update(['value' => null, 'updated_at' => now()]);
        }
    }
};
