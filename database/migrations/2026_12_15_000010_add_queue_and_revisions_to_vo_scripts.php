<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VO Generator lewat antrean: satu kolom prompt (berisi juga arahan format dan alur narasi), status pembuatan, dan riwayat revisi naskah.
 * Baris lama tetap terbaca: status bawaan `done`, kolom brief/komentar/fakta lama tidak dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vo_script_generations', function (Blueprint $table) {
            $table->text('prompt')->nullable()->after('duration_seconds');
            $table->string('status', 16)->default('done')->after('prompt');
            $table->string('error', 255)->nullable()->after('status');
            $table->timestamp('started_at')->nullable()->after('error');
            $table->timestamp('finished_at')->nullable()->after('started_at');
            $table->text('brief')->nullable()->change();
            $table->json('script')->nullable()->change();
        });

        Schema::create('vo_script_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vo_script_generation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('version');
            $table->string('kind', 10);
            $table->string('instruction', 500)->nullable();
            $table->text('text')->nullable();
            $table->string('status', 16)->default('done');
            $table->string('error', 255)->nullable();
            $table->timestamps();

            $table->index(['vo_script_generation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vo_script_revisions');

        Schema::table('vo_script_generations', function (Blueprint $table) {
            $table->dropColumn(['prompt', 'status', 'error', 'started_at', 'finished_at']);
        });
    }
};
