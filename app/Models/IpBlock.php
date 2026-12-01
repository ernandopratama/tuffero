<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * IP yang diblokir Super Admin (D-185): hanya login, checkout, dan kirim/verifikasi kode WhatsApp yang ditolak.
 *
 * @property CarbonInterface|null $expires_at
 */
class IpBlock extends Model
{
    private const CACHE = 'ip-blocks';

    protected $fillable = ['ip', 'reason', 'expires_at', 'created_by_user_id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @param  Builder<IpBlock>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** Daftar disimpan di cache 60 detik supaya rute yang dijaga tidak menambah kueri; dikosongkan saat blokir berubah. */
    public static function blocks(?string $ip): bool
    {
        if (! $ip) {
            return false;
        }

        $list = Cache::remember(self::CACHE, 60, fn () => self::active()->pluck('expires_at', 'ip')
            ->map(fn ($at) => $at?->getTimestamp())->all());

        return array_key_exists($ip, $list) && ($list[$ip] === null || $list[$ip] > now()->getTimestamp());
    }

    public static function forgetCache(): void
    {
        Cache::forget(self::CACHE);
    }
}
