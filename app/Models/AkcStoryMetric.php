<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Angka kumulatif satu cerita @alurkisahcerita yang sudah diposting, sampai tanggal ukur (D-188).
 *
 * @property CarbonInterface $measured_on
 */
#[Fillable(['post_url', 'measured_on', 'views', 'reach', 'likes', 'comments', 'shares', 'saves'])]
class AkcStoryMetric extends Model
{
    use HasPublicId;

    public const NUMBERS = ['views', 'reach', 'likes', 'comments', 'shares', 'saves'];

    protected function casts(): array
    {
        return ['measured_on' => 'date'];
    }

    /** @return BelongsTo<AkcStory, $this> */
    public function story(): BelongsTo
    {
        return $this->belongsTo(AkcStory::class, 'akc_story_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
