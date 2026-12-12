<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vo_script_generations', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('brand', 20);
            $table->string('product', 150)->nullable();
            $table->unsignedSmallInteger('duration_seconds');
            $table->text('brief');
            $table->string('comment', 500)->nullable();
            $table->text('facts')->nullable();
            $table->json('script');
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vo_script_generations');
    }
};
