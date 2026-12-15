<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu pemasangan aplikasi toko (Android atau iPhone) milik member yang menerima notifikasi push (D-224).
 * Kolom diisi lewat forceFill di AppDeviceController, jadi tidak ada atribut yang bisa diisi massal.
 */
class AppDevice extends Model
{
    public const PLATFORMS = ['android', 'ios'];

    /** @var list<string> */
    protected $hidden = ['token', 'token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'promo_opt_in' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
