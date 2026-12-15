<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Penanda aplikasi toko Android dan iPhone (D-224): Capacitor menambahkan `TufferoApp/<versi>` ke user agent. Hanya untuk tampilan
 * (sembunyikan kartu pasang PWA, pakai login native, tampilkan kartu notifikasi). Bukan kontrol akses: user agent bisa dipalsukan.
 */
final class InApp
{
    public static function is(Request $request): bool
    {
        return str_contains((string) $request->userAgent(), 'TufferoApp/');
    }
}
