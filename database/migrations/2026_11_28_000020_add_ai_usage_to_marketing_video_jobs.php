<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pemakaian AI per versi produksi video (D-169): laptop editor melaporkan token dan perkiraan biaya Claude Code (setara harga API)
 * setelah agen selesai. `ai_usage` berisi ringkasan per model, giliran, dan durasi; `ai_cost_usd` dipisah supaya mudah dijumlah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_video_jobs', function (Blueprint $table) {
            $table->decimal('ai_cost_usd', 10, 4)->nullable()->after('preview_size');
            $table->json('ai_usage')->nullable()->after('ai_cost_usd');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_video_jobs', function (Blueprint $table) {
            $table->dropColumn(['ai_cost_usd', 'ai_usage']);
        });
    }
};
