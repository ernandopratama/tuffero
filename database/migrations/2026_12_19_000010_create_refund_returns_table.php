<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-239: pengiriman balik barang retur (resi Biteship untuk pelanggan) dan ACC refund oleh Admin Toko.
 * Tabel terpisah dari `shipments` karena tabel itu satu baris per pesanan. Saklar `refund.return_label_enabled` mulai mati.
 * Izin berpindah: `refunds.decide` dari Pemilik ke Admin Toko; izin baru `refunds.receive` untuk Gudang dan Admin Toko.
 */
return new class extends Migration
{
    private const RECEIVE = 'refunds.receive';

    public function up(): void
    {
        Schema::create('refund_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('refund_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('courier_code', 20);
            $table->string('service_code', 30);
            $table->string('courier_label', 100);
            // Ongkir retur saat pengajuan. `payer`: customer (dipotong dari dana refund) atau store (salah kirim).
            $table->unsignedInteger('fee');
            $table->string('payer', 10);
            $table->unsignedInteger('weight_gram');
            // Alamat jemput: salinan alamat kirim pesanan (data pribadi, ikut dihapus PrivacyService).
            $table->json('pickup_address');
            $table->string('status', 30)->default('pending');
            // Penerbitan resi ke berapa; ikut di reference_id Biteship supaya resi pengganti tidak dianggap ganda.
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->string('provider_order_id', 64)->nullable()->unique();
            $table->string('waybill_id', 64)->nullable();
            $table->string('routing_code', 64)->nullable();
            $table->dateTime('issued_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->string('received_condition', 10)->nullable();
            $table->string('received_note', 255)->nullable();
            $table->foreignId('received_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            // Ongkir retur yang dipotong dari dana refund, diisi saat ACC (D-239).
            $table->unsignedInteger('return_fee')->default(0)->after('shipping_amount');
        });

        DB::table('settings')->insertOrIgnore([
            'key' => 'refund.return_label_enabled', 'value' => '0', 'type' => 'int', 'group' => 'refund', 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->permissions(function () {
            Permission::findOrCreate(self::RECEIVE, 'web');
            foreach (['refunds.view', 'refunds.decide'] as $name) {
                Permission::findOrCreate($name, 'web');
            }
            $this->role('super-admin')?->givePermissionTo(self::RECEIVE);
            $this->role('warehouse')?->givePermissionTo(self::RECEIVE);
            $this->role('store-admin')?->givePermissionTo(['refunds.view', 'refunds.decide', self::RECEIVE]);
            $this->role('owner')?->revokePermissionTo('refunds.decide');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_returns');
        Schema::table('refunds', fn (Blueprint $table) => $table->dropColumn('return_fee'));
        DB::table('settings')->where('key', 'refund.return_label_enabled')->delete();

        $this->permissions(function () {
            $this->role('owner')?->givePermissionTo('refunds.decide');
            $this->role('store-admin')?->revokePermissionTo(['refunds.view', 'refunds.decide']);
            Permission::where('name', self::RECEIVE)->where('guard_name', 'web')->delete();
        });
    }

    private function permissions(callable $change): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $change();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function role(string $name): ?Role
    {
        return Role::where('name', $name)->where('guard_name', 'web')->first();
    }
};
