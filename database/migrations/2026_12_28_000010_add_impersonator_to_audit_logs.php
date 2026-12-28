<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** D-285: Super Admin yang sedang masuk sebagai staf saat entri audit atau riwayat status dibuat. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['audit_logs', 'order_status_histories'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('impersonator_user_id')->nullable()->after('actor_user_id')->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['audit_logs', 'order_status_histories'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('impersonator_user_id');
            });
        }
    }
};
