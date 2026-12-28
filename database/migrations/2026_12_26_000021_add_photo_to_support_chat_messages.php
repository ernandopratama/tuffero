<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Foto di chat CS (D-283): jalur berkas di disk privat. Hanya menambah kolom. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_chat_messages', fn (Blueprint $table) => $table->string('photo_path', 80)->nullable()->after('body'));
    }

    public function down(): void
    {
        Schema::table('support_chat_messages', fn (Blueprint $table) => $table->dropColumn('photo_path'));
    }
};
