<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-213: rata-rata pemakaian server per menit untuk halaman Sistem dan Server. Dicatat `server:metrics` dari /proc,
 * disimpan 30 hari (semula 7). Tanpa data pelanggan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_metrics', function (Blueprint $table) {
            $table->id();
            $table->timestamp('recorded_at')->index();
            $table->decimal('cpu', 5, 2);
            $table->decimal('memory', 5, 2);
            $table->decimal('swap', 5, 2)->nullable();
            $table->decimal('disk', 5, 2)->nullable();
            $table->decimal('load1', 6, 2);
            $table->decimal('load5', 6, 2);
            $table->decimal('load15', 6, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_metrics');
    }
};
