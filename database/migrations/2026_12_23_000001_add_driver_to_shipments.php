<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Nama dan nomor kurir yang ditugaskan Biteship (D-261). */
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('driver_name', 100)->nullable();
            $table->string('driver_phone', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn(['driver_name', 'driver_phone']);
        });
    }
};
