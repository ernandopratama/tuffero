<?php

namespace App\Services\Social;

use RuntimeException;

/**
 * Galat dari API platform media sosial. Pesan sengaja pendek (status HTTP atau kode galat platform), tanpa isi respons,
 * supaya token atau data akun tidak terbawa ke log dan kolom `last_error`.
 */
class SocialPlatformException extends RuntimeException
{
    /** @param  bool  $tokenRejected  token ditolak platform: koneksi perlu dihubungkan ulang */
    public function __construct(string $message, public readonly bool $tokenRejected = false)
    {
        parent::__construct($message);
    }
}
