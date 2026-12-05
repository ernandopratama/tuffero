<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bahan draf video dari tim: foto (disimpan ulang sebagai WebP) atau video (MP4/MOV apa adanya). `scene` kosong berarti
 * Bahan tambahan (dulu "Foto acuan", dirujuk storyboard sebagai "foto N"); `scene` terisi berarti bahan untuk adegan itu.
 * Berkasnya di disk privat `local`, hanya terbuka lewat rute admin yang dijaga izin dan pekerja yang sedang mengerjakannya.
 */
#[Fillable(['path', 'kind', 'mime', 'original_name', 'size_bytes', 'scene', 'uploaded_by_user_id'])]
class MarketingDraftReference extends Model
{
    use HasPublicId;

    /** Batas bahan per adegan; storyboard menyarankan 1 atau 2 lewat `assets`. */
    public const MAX_PER_SCENE = 2;

    /** Jenis berkas per MIME hasil deteksi isi: [jenis, ekstensi simpan]. */
    public const TYPES = [
        'image/jpeg' => ['image', 'webp'],
        'image/png' => ['image', 'webp'],
        'video/mp4' => ['video', 'mp4'],
        'video/quicktime' => ['video', 'mov'],
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['scene' => 'integer', 'size_bytes' => 'integer'];
    }

    /** @return BelongsTo<MarketingDraft, $this> */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(MarketingDraft::class, 'marketing_draft_id');
    }

    public function extension(): string
    {
        return pathinfo($this->path, PATHINFO_EXTENSION);
    }
}
