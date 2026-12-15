<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Foto ulasan produk (maksimal 3 per ulasan, disimpan ulang sebagai WebP) dan izin `product_reviews.moderate`
 * (sembunyikan dan tampilkan ulasan) untuk Admin Toko dan Super Admin. Hanya menambah; data dan izin lain tidak disentuh.
 */
return new class extends Migration
{
    private const PERMISSION = 'product_reviews.moderate';

    private const ROLES = ['store-admin', 'super-admin'];

    public function up(): void
    {
        Schema::create('product_review_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_review_id')->constrained()->cascadeOnDelete();
            // Path acak di disk publik (ImageService::randomPath), tanpa nama asli berkas.
            $table->string('path', 120);
            $table->string('thumb_path', 120);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();

            $table->index(['product_review_id', 'position']);
        });

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::findOrCreate(self::PERMISSION, 'web');
            Role::whereIn('name', self::ROLES)->where('guard_name', 'web')->get()->each->givePermissionTo(self::PERMISSION);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_review_photos');

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::where('name', self::PERMISSION)->where('guard_name', 'web')->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
