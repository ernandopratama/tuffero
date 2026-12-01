<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_cancellation_requests', function (Blueprint $table) {
            // Pilihan alasan dari form pelanggan (OrderCancellationRequest::REASONS). Pengajuan lama tetap null.
            $table->string('reason_code', 30)->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('order_cancellation_requests', function (Blueprint $table) {
            $table->dropColumn('reason_code');
        });
    }
};
