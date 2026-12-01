<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Antrean produksi video (D-166). Satu baris = satu versi yang dikerjakan pekerja di laptop editor: `generate` (versi pertama),
 * `revise` (versi baru dari prompt revisi Marketing), atau `final` (render penuh setelah hasil disetujui). Pekerja melaporkan tahap,
 * keterangan, dan progres; preview disimpan di disk privat. Prompt revisi disimpan apa adanya sebagai data (bukan perintah) dan
 * dicatat di Audit Log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_video_jobs', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('marketing_draft_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            $table->string('kind', 10);
            $table->text('prompt')->nullable();
            $table->string('status', 15)->default('queued');
            $table->string('stage', 15)->default('antre');
            $table->string('message', 300)->nullable();
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('question')->nullable();
            $table->string('error', 500)->nullable();
            $table->string('preview_path')->nullable();
            $table->unsignedInteger('preview_size')->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
            $table->unique(['marketing_draft_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_video_jobs');
    }
};
