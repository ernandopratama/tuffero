<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-211: storyboard Rekaman staf. Pekerja mengirim storyboard (adegan, klip, gerak, transisi, musik, efek) dan bingkai per
 * adegan; pembuat video menyetujui sebelum render. Pekerjaan render membawa salinan storyboard yang disetujui.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_video_jobs', function (Blueprint $table) {
            $table->json('storyboard')->nullable()->after('question');
            $table->timestamp('storyboard_approved_at')->nullable()->after('storyboard');
            $table->foreignId('storyboard_approved_by_user_id')->nullable()->after('storyboard_approved_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_video_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('storyboard_approved_by_user_id');
            $table->dropColumn(['storyboard', 'storyboard_approved_at']);
        });
    }
};
