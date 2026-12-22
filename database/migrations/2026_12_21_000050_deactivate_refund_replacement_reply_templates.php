<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * D-251: kirim ulang dan voucher pindah ke menu Retur & Tukar dengan template retur sendiri, jadi dua template refund lama ini
 * dinonaktifkan sekali (tidak dihapus; CS bisa menyalakannya lagi di Template Balasan). Berjalan sekali, jadi pilihan CS sesudahnya tidak ditimpa.
 */
return new class extends Migration
{
    private const TITLES = ['Refund diselesaikan dengan kirim ulang barang', 'Refund diselesaikan dengan voucher pengganti'];

    public function up(): void
    {
        DB::table('reply_templates')->whereIn('title', self::TITLES)->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('reply_templates')->whereIn('title', self::TITLES)->update(['is_active' => true, 'updated_at' => now()]);
    }
};
