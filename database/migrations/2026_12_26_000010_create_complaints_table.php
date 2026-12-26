<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan masalah pelanggan ke CS (D-282). Form refund/retur baru bisa dikirim setelah CS membukanya dari laporan ini.
 * Pengajuan lama tidak punya laporan (`refunds.complaint_id` null) dan tetap berjalan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complaints', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('complaint_number', 20)->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->string('reason_type', 30);
            $table->text('message');
            // Kapan pelanggan menghubungi kami: dasar batas klaim. Bisa lebih awal dari created_at bila dicatat CS.
            $table->dateTime('reported_at');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('due_at');
            $table->dateTime('overdue_notified_at')->nullable();
            $table->foreignId('opened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('closed_at')->nullable();
            $table->string('closed_reason', 255)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['status', 'due_at']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignId('complaint_id')->nullable()->after('order_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('complaint_id');
        });
        Schema::dropIfExists('complaints');
    }
};
