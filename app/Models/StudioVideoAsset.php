<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Bahan Studio Video (D-168). Berkas di disk privat `local`, hanya terbuka lewat rute admin `studio.manage` dan pekerja yang sedang mengerjakannya. */
#[Fillable(['kind', 'original_name', 'path', 'mime', 'size_bytes', 'uploaded_by_user_id'])]
class StudioVideoAsset extends Model
{
    use HasPublicId;

    public const MAX_PER_VIDEO = 10;

    /** @return BelongsTo<StudioVideo, $this> */
    public function studioVideo(): BelongsTo
    {
        return $this->belongsTo(StudioVideo::class);
    }
}
