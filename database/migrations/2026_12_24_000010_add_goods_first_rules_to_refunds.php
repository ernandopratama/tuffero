<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-270: dana kembali setelah barang diterima. Pengecualian kirim balik per pengajuan (Admin Toko, dengan catatan) dan batas kirim balik.
 * Hanya menambah kolom. Pengajuan yang sudah disetujui tidak dihitung ulang dan tidak diberi batas (`send_by` null); yang wajib kirim balik
 * tanpa resi Tuffero diberi baris `self_sent` supaya barangnya bisa diperiksa gudang, menggantikan centang CS (D-246).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dateTime('goods_waived_at')->nullable()->after('goods_back_required');
            $table->foreignId('goods_waived_by_user_id')->nullable()->after('goods_waived_at')->constrained('users')->nullOnDelete();
            $table->string('goods_waived_note', 255)->nullable()->after('goods_waived_by_user_id');
        });

        Schema::table('refund_returns', function (Blueprint $table) {
            $table->dateTime('send_by')->nullable()->after('expires_at');
            $table->dateTime('reminded_at')->nullable()->after('send_by');
        });

        $waiting = DB::table('refunds')->join('orders', 'orders.id', '=', 'refunds.order_id')
            ->where('refunds.status', 'approved')->where('refunds.goods_back_required', true)
            ->whereNotExists(fn ($query) => $query->from('refund_returns')->whereColumn('refund_returns.refund_id', 'refunds.id'))
            ->get(['refunds.id', 'orders.shipping_address']);

        foreach ($waiting as $row) {
            DB::table('refund_returns')->insert([
                'refund_id' => $row->id, 'courier_code' => 'self', 'service_code' => 'self', 'courier_label' => 'Dikirim sendiri oleh pelanggan',
                'fee' => 0, 'payer' => 'store', 'weight_gram' => 0, 'pickup_address' => $row->shipping_address, 'status' => 'self_sent',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('refund_returns')->where('status', 'self_sent')->whereNull('received_at')->delete();
        Schema::table('refund_returns', fn (Blueprint $table) => $table->dropColumn(['send_by', 'reminded_at']));
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('goods_waived_by_user_id');
            $table->dropColumn(['goods_waived_at', 'goods_waived_note']);
        });
    }
};
