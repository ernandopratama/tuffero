<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tautan posting diisi saat draf ditandai diposting (D-248), supaya angka per video TikTok bisa dicocokkan tanpa catatan manual dulu. */
    public function up(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table) {
            $table->string('post_url', 500)->nullable()->after('posted_at');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table) {
            $table->dropColumn('post_url');
        });
    }
};
