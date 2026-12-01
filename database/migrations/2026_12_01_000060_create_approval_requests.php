<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-186: persetujuan dua orang. Perubahan berisiko (harga varian turun lebih dari 30%, stok manual lebih dari 50 pcs, voucher
 * diskon besar, role Super Admin atau Pemilik) disimpan sebagai permintaan dan baru dijalankan setelah disetujui orang lain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('type', 30);
            $table->nullableMorphs('subject');
            $table->json('payload');
            $table->string('summary', 255);
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // pending, approved, rejected, expired, failed (disetujui tetapi tidak bisa dijalankan lagi, mis. stok sudah berubah).
            $table->string('status', 10)->default('pending');
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_note', 255)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $permission = Permission::findOrCreate('approvals.decide', 'web');
            foreach (['super-admin', 'owner'] as $name) {
                Role::where('name', $name)->where('guard_name', 'web')->first()?->givePermissionTo($permission);
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_requests');

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::where('name', 'approvals.decide')->where('guard_name', 'web')->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
