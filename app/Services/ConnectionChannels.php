<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Master koneksi pelanggan (D-156): WhatsApp saja, email saja, keduanya, atau mati. Mengatur tombol hubungi CS dan pesan
 * otomatis ke pelanggan. `auto` mengikuti APP_ENV (config/connection.php), jadi lokal, dev, dan production bisa berbeda
 * tanpa mengubah kode; Super Admin menimpanya di Pengaturan.
 */
class ConnectionChannels
{
    public const KEY = 'connection.channels';

    public const MODES = ['both', 'whatsapp', 'email', 'off'];

    /** Nilai yang boleh disimpan: `auto` ditambah semua mode. */
    public const VALUES = ['auto', ...self::MODES];

    /** Mode yang berlaku di lingkungan ini. */
    public static function mode(): string
    {
        $value = (string) Setting::where('key', self::KEY)->value('value');

        return in_array($value, self::MODES, true) ? $value : self::environmentDefault();
    }

    public static function environmentDefault(): string
    {
        $default = config('connection.defaults.'.app()->environment());

        return in_array($default, self::MODES, true) ? $default : (string) config('connection.fallback', 'both');
    }

    public static function whatsapp(): bool
    {
        return in_array(self::mode(), ['both', 'whatsapp'], true);
    }

    public static function email(): bool
    {
        return in_array(self::mode(), ['both', 'email'], true);
    }

    public static function allows(string $channel): bool
    {
        return $channel === 'whatsapp' ? self::whatsapp() : self::email();
    }
}
