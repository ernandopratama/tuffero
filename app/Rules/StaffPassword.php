<?php

namespace App\Rules;

use Illuminate\Validation\Rules\Password;

/**
 * Aturan password akun staf (D-177), dipakai form akun, ganti password, dan perintah artisan.
 * `uncompromised` mengecek Have I Been Pwned: hanya 5 karakter awal hash SHA-1 yang dikirim, bukan password.
 * Bila layanan itu tidak bisa dihubungi, Laravel meloloskan password, jadi gangguan jaringan tidak mengunci pembuatan akun.
 */
class StaffPassword
{
    public static function rule(): Password
    {
        return Password::min(12)->mixedCase()->numbers()->uncompromised();
    }
}
