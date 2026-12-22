<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Angka semua video akun dari API resmi (D-254), termasuk video tanpa draf. Satu baris per video per hari (WIB);
     * sinkron ulang di hari yang sama memperbarui baris itu. Aditif, tabel lain tidak diubah.
     */
    public function up(): void
    {
        Schema::create('social_video_metrics', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);
            $table->string('video_id', 40);
            $table->string('title', 300)->nullable();
            $table->string('share_url', 500)->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->date('measured_on');
            $table->unsignedBigInteger('views');
            $table->unsignedBigInteger('likes');
            $table->unsignedBigInteger('comments');
            $table->unsignedBigInteger('shares');
            $table->timestamps();

            $table->unique(['platform', 'video_id', 'measured_on']);
            $table->index(['platform', 'measured_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_video_metrics');
    }
};
