<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu revisi naskah VO terpilih: lewat AI (`ai`, berjalan di antrean), suntingan langsung (`manual`), atau kembali ke teks
 * sebelumnya (`restore`). Riwayat tidak pernah ditimpa; teks yang dipakai disalin ke `script.versions` naskahnya.
 */
#[Fillable(['vo_script_generation_id', 'user_id', 'version', 'kind', 'style', 'instruction', 'text', 'status', 'error'])]
class VoScriptRevision extends Model
{
    public const AI = 'ai';

    public const MANUAL = 'manual';

    public const RESTORE = 'restore';

    public const MAX_INSTRUCTION = 500;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    /** @return BelongsTo<VoScriptGeneration, $this> */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(VoScriptGeneration::class, 'vo_script_generation_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
