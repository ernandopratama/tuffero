<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Perihal chat dan permintaan refund/retur yang menunggu keputusan CS (D-293). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_chats', function (Blueprint $table) {
            $table->string('topic', 20)->nullable()->after('order_id');
            // Saat pelanggan meminta refund/retur; batas klaim dihitung sampai waktu ini. Null = tidak ada yang menunggu CS.
            $table->dateTime('refund_requested_at')->nullable()->after('topic');
        });
    }

    public function down(): void
    {
        Schema::table('support_chats', fn (Blueprint $table) => $table->dropColumn(['topic', 'refund_requested_at']));
    }
};
