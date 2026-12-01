<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Cerita Instagram @alurkisahcerita (D-188). Admin AKC menyusun dan mengajukan, Pemilik atau Super Admin memutuskan,
 * publikasi tetap manual: `posted` hanya penanda bahwa cerita sudah diposting sendiri.
 *
 * @property list<string>|null $slides
 * @property CarbonInterface|null $scheduled_on
 * @property CarbonInterface|null $submitted_at
 * @property CarbonInterface|null $reviewed_at
 * @property CarbonInterface|null $posted_at
 */
// status, nomor, penulis, dan kolom keputusan tidak fillable: hanya berubah lewat AkcStoryService.
#[Fillable(['format', 'title', 'body', 'slides', 'caption', 'scheduled_on'])]
class AkcStory extends Model
{
    use HasPublicId;
    use SoftDeletes;

    public const DRAFT = 'draft';

    public const IN_REVIEW = 'in_review';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const POSTED = 'posted';

    public const FORMATS = ['carousel' => 'Carousel', 'reels' => 'Reels', 'narrated_video' => 'Video narasi', 'long_caption' => 'Caption panjang'];

    /** Cerita hanya boleh disunting atau dihapus saat belum diajukan atau setelah ditolak. */
    public const EDITABLE = [self::DRAFT, self::REJECTED];

    /** Batas Instagram: 20 slide per carousel, caption 2.200 karakter. */
    public const MAX_SLIDES = 20;

    public const MAX_CAPTION = 2200;

    protected function casts(): array
    {
        return [
            'slides' => 'array',
            'scheduled_on' => 'date',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
