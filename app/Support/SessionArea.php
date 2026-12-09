<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * D-207: dashboard admin dan toko memakai sesi terpisah (cookie sesi dan cookie CSRF sendiri), jadi satu browser bisa memegang
 * akun staf di /login dan akun pelanggan di /masuk sekaligus. Header hanya memilih cookie milik pengirim sendiri, bukan hak akses:
 * rute admin tetap dijaga `staff` dan permission.
 */
final class SessionArea
{
    /** Dikirim SPA admin untuk rute bersama (/api/v1/auth/*, /sanctum/csrf-cookie). */
    public const HEADER = 'X-Tuffero-Area';

    public const ADMIN = 'admin';

    public static function isAdmin(Request $request): bool
    {
        return $request->is('login', 'lupa-kata-sandi', 'admin', 'admin/*', 'api/v1/admin/*')
            || $request->header(self::HEADER) === self::ADMIN;
    }
}
