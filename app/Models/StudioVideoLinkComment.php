<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Komentar anonim dari link preview Studio Video. Lampiran gambar disimpan ulang sebagai WebP di folder video
 * (`{prefix}/komentar/`), jadi ikut terhapus bila videonya dihapus.
 *
 * @property CarbonInterface|null $used_at
 */
class StudioVideoLinkComment extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['at_seconds' => 'float', 'used_at' => 'datetime'];
    }

    /** @return BelongsTo<StudioVideoLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(StudioVideoLink::class, 'studio_video_link_id');
    }

    /** @return BelongsTo<StudioVideo, $this> */
    public function studioVideo(): BelongsTo
    {
        return $this->belongsTo(StudioVideo::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'used_by_user_id');
    }
}
