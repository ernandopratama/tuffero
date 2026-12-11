<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat Generator Skrip VO: brief dari tim dan skrip dari AI (pilihan hook, context, solusi, CTA). Bukan draf: tidak diajukan
 * atau disetujui, tim cukup menyalinnya.
 *
 * @property array{versions: list<string>, selected: int} $script Naskah utuh pilihan AI dan indeks yang dipakai.
 */
#[Fillable(['user_id', 'brand', 'product', 'duration_seconds', 'brief', 'comment', 'facts', 'script'])]
class VoScriptGeneration extends Model
{
    use HasPublicId;

    /** Pilihan durasi video; naskah minimal 100 kata, jadi mulai dari 45 detik. */
    public const DURATIONS = [45, 60, 90];

    public const BRANDS = ['tuffero' => 'Tuffero', 'king-abdi' => 'King Abdi'];

    /** Jenis produk di toko yang milik King Abdi; produk tayang lainnya milik Tuffero. */
    public const KING_ABDI_TYPES = ['sambal', 'terasi', 'lainnya-paket'];

    /** Nama produk tayang untuk satu brand. @return list<string> */
    public static function productNames(string $brand): array
    {
        $kingAbdi = fn ($type) => $type->whereIn('slug', self::KING_ABDI_TYPES);

        return Product::where('is_published', true)
            ->when($brand === 'king-abdi', fn ($query) => $query->whereHas('type', $kingAbdi), fn ($query) => $query->whereDoesntHave('type', $kingAbdi))
            ->orderBy('name')->limit(60)->pluck('name')->all();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['script' => 'array', 'duration_seconds' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
