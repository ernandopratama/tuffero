<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Bagikan Studio Video (D-183). `studio_video_id` kosong = semua video milik `owner_user_id`, termasuk yang dibuat nanti. */
#[Fillable(['owner_user_id', 'studio_video_id', 'user_id', 'can_edit'])]
class StudioVideoShare extends Model
{
    use HasPublicId;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['can_edit' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /** @return BelongsTo<StudioVideo, $this> */
    public function studioVideo(): BelongsTo
    {
        return $this->belongsTo(StudioVideo::class);
    }
}
