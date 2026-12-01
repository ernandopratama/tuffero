<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Setting;

/**
 * Saklar gateway pembayaran (D-169). Pilihan Super Admin hanya berlaku untuk pembayaran BARU; pesanan yang pembayarannya
 * sudah dibuat tetap diproses gateway asalnya (cek status, pembatalan), supaya tidak bisa dibayar di dua gateway.
 */
class PaymentGateways
{
    public const KEY = 'payment.gateway';

    public const NAMES = ['midtrans' => 'Midtrans', 'doku' => 'DOKU'];

    public static function current(): string
    {
        $value = (string) Setting::where('key', self::KEY)->value('value');

        return isset(self::NAMES[$value]) ? $value : 'midtrans';
    }

    public static function for(Order $order): string
    {
        return $order->payment_gateway ?? ($order->snap_token ? 'midtrans' : self::current());
    }

    public static function service(string $gateway): MidtransService|DokuService
    {
        return app($gateway === 'doku' ? DokuService::class : MidtransService::class);
    }

    /**
     * Ringkasan untuk halaman Pengaturan. Tidak pernah memuat kunci.
     *
     * @return array<string, array{name: string, ready: bool, production: bool}>
     */
    public static function overview(): array
    {
        return collect(self::NAMES)->map(fn (string $name, string $key) => [
            'name' => $name,
            'ready' => self::service($key)->enabled(),
            'production' => (bool) config("services.{$key}.is_production"),
        ])->all();
    }
}
