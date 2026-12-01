<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-188 tahap 3: laporan riset AI untuk @alurkisahcerita (Claude API + pencarian web). Bahan baca tim, bukan konten untuk diposting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('akc_research', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('title', 150);
            $table->text('body');
            $table->json('sources');
            $table->string('source_period', 100);
            // `manual` dari tombol Riset ide, `scheduled` dari jadwal mingguan.
            $table->string('origin', 20);
            $table->string('brief', 1000)->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('akc_research');
    }
};
