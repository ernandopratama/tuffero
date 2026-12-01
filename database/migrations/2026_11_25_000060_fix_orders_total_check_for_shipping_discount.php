<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Gratis ongkir (D-126) menambah kolom shipping_discount, tetapi CHECK total belum ikut berubah, sehingga setiap pesanan
     * dengan voucher ongkir ditolak MySQL (error 3819, "Pesanan belum bisa dibuat"). Rumus yang benar:
     * total = subtotal - discount_total + shipping_fee - shipping_discount. CHECK hanya dibuat di MySQL (lihat migrasi order).
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_total_valid');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_total_valid CHECK (total = subtotal - discount_total + shipping_fee - shipping_discount)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_shipping_discount_valid CHECK (shipping_discount <= shipping_fee)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_shipping_discount_valid');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_total_valid');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_total_valid CHECK (total = subtotal - discount_total + shipping_fee)');
    }
};
