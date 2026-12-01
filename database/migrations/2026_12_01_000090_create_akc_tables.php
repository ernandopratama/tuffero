<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-188 tahap 2: profil niche dan cerita untuk Instagram @alurkisahcerita. Terpisah dari `marketing_drafts` karena draf Tuffero
 * boleh dilihat semua role. Publikasi tetap manual; `posted` hanya penanda.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Satu baris untuk satu akun; dipakai juga sebagai bahan riset AI (tahap 3).
        Schema::create('akc_profiles', function (Blueprint $table) {
            $table->id();
            $table->text('niche')->nullable();
            $table->text('audience')->nullable();
            $table->text('tone')->nullable();
            $table->text('avoid')->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('akc_stories', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedInteger('number')->unique();
            $table->string('format', 20);
            $table->string('title', 150);
            $table->text('body');
            $table->json('slides')->nullable();
            $table->text('caption')->nullable();
            $table->date('scheduled_on')->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('submitted_at')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->dateTime('posted_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'scheduled_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('akc_stories');
        Schema::dropIfExists('akc_profiles');
    }
};
