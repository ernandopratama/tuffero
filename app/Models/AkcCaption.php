<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat Generator Caption @alurkisahcerita (D-188). Hanya dibuat AkcCaptionGenerator; tidak ada kolom yang diisi dari formulir.
 *
 * @property list<string> $captions
 */
class AkcCaption extends Model
{
    use HasPublicId;

    protected function casts(): array
    {
        return ['captions' => 'array'];
    }

    /** @return BelongsTo<AkcStory, $this> */
    public function story(): BelongsTo
    {
        return $this->belongsTo(AkcStory::class, 'akc_story_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
