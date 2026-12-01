<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-188 tahap 5a: metrik @alurkisahcerita, diisi manual dari Insights Instagram. Terpisah dari metrik Tuffero (D-150, D-151).
 * Angka kosong berarti tidak tersedia, bukan 0. `source` disiapkan untuk tarikan Instagram Login (tahap 5b).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Performa akun per periode (1, 7, atau 30 hari); angka unik seperti reach tidak dijumlah antarhari.
        Schema::create('akc_account_metrics', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedTinyInteger('period_days');
            $table->date('period_end');
            $table->string('source', 20)->default('manual');
            $table->unsignedBigInteger('followers_total');
            $table->unsignedBigInteger('followers_gained')->nullable();
            $table->unsignedBigInteger('views')->nullable();
            $table->unsignedBigInteger('accounts_reached')->nullable();
            $table->unsignedBigInteger('accounts_engaged')->nullable();
            $table->unsignedBigInteger('interactions')->nullable();
            $table->unsignedBigInteger('profile_visits')->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['period_days', 'period_end']);
        });

        // Angka kumulatif satu cerita yang sudah diposting sampai tanggal ukur.
        Schema::create('akc_story_metrics', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('akc_story_id')->constrained('akc_stories')->cascadeOnDelete();
            $table->string('post_url', 500)->nullable();
            $table->date('measured_on');
            $table->string('source', 20)->default('manual');
            $table->unsignedBigInteger('views')->nullable();
            $table->unsignedBigInteger('reach')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('comments')->nullable();
            $table->unsignedBigInteger('shares')->nullable();
            $table->unsignedBigInteger('saves')->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['akc_story_id', 'measured_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('akc_story_metrics');
        Schema::dropIfExists('akc_account_metrics');
    }
};
