<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Kunci situs (D-162): toko hanya bisa dibuka dengan password situs. Hanya hash password yang disimpan, di baris pengaturan
 * yang sengaja tidak ada di Setting::RULES sehingga tidak pernah dikirim API pengaturan.
 */
class SiteLock
{
    public const ENABLED_KEY = 'site.lock_enabled';

    /** D-304: toko tetap terbuka, tetapi checkout dan klaim voucher ditutup dan harga disembunyikan (D-305) untuk pengunjung biasa. */
    public const ORDERS_KEY = 'site.orders_locked';

    public const PASSWORD_KEY = 'site.lock_password_hash';

    public const COOKIE = 'tuffero_access';

    private const DAYS = 7;

    public static function enabled(): bool
    {
        return Setting::where('key', self::ENABLED_KEY)->value('value') === '1';
    }

    public static function ordersLockOn(): bool
    {
        return Setting::where('key', self::ORDERS_KEY)->value('value') === '1';
    }

    /** Tim yang sudah memasukkan password di /akses tetap bisa memesan, supaya alur lengkap bisa diuji sebelum toko dibuka. */
    public static function ordersLocked(Request $request): bool
    {
        return self::ordersLockOn() && ! self::isTeam($request);
    }

    public static function isTeam(Request $request): bool
    {
        return self::unlocked($request->cookie(self::COOKIE));
    }

    public static function passwordHash(): string
    {
        return (string) Setting::where('key', self::PASSWORD_KEY)->value('value');
    }

    public static function matches(string $password): bool
    {
        $hash = self::passwordHash();

        return $hash !== '' && Hash::check($password, $hash);
    }

    public static function cookie(bool $secure): Cookie
    {
        $expires = now()->addDays(self::DAYS)->getTimestamp();

        return cookie(self::COOKIE, $expires.'.'.self::sign($expires), self::DAYS * 1440, '/', null, $secure, true, false, 'lax');
    }

    public static function unlocked(mixed $token): bool
    {
        if (! is_string($token) || ! str_contains($token, '.')) {
            return false;
        }

        [$expires, $signature] = explode('.', $token, 2);

        return ctype_digit($expires) && (int) $expires > now()->getTimestamp() && hash_equals(self::sign((int) $expires), $signature);
    }

    /** Hash password ikut ditandatangani: mengganti password langsung menghanguskan semua akses lama. */
    private static function sign(int $expires): string
    {
        return hash_hmac('sha256', 'site-lock|'.$expires.'|'.self::passwordHash(), (string) config('app.key'));
    }
}
