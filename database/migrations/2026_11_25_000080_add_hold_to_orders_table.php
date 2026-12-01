<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Hold manual oleh staf (tanpa pengajuan batal). Hold otomatis tetap dari pengajuan batal yang terbuka.
            // Dikosongkan saat dilepas; siapa dan alasannya tercatat di audit_logs.
            $table->dateTime('held_at')->nullable();
            $table->foreignId('held_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('hold_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('held_by_user_id');
            $table->dropColumn(['held_at', 'hold_reason']);
        });
    }
};
