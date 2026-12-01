<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Profil niche @alurkisahcerita (D-188). Hanya satu baris; tidak pernah berisi data Tuffero. */
#[Fillable(['niche', 'audience', 'tone', 'avoid'])]
class AkcProfile extends Model
{
    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? new self;
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
