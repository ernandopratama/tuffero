<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Laporan riset AI @alurkisahcerita (D-188). Hanya dibuat AkcResearchGenerator; tidak ada kolom yang diisi dari formulir.
 *
 * @property list<array{title: string, url: string}> $sources
 */
class AkcResearch extends Model
{
    use HasPublicId;
    use SoftDeletes;

    public const MANUAL = 'manual';

    public const SCHEDULED = 'scheduled';

    protected $table = 'akc_research';

    protected function casts(): array
    {
        return ['sources' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }
}
