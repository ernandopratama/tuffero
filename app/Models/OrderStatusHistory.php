<?php

namespace App\Models;

use App\Support\Impersonation;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int|null $impersonator_user_id
 */
#[Fillable(['refund_id', 'status_type', 'from_status', 'to_status', 'source', 'actor_user_id', 'impersonator_user_id', 'reason'])]
class OrderStatusHistory extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::creating(function (self $history) {
            $history->impersonator_user_id ??= Impersonation::id();
        });
    }

    /** Nama pelaku untuk riwayat status; D-285: ditandai bila Super Admin yang memakai akunnya. */
    public function actorLabel(): ?string
    {
        $name = $this->actor?->name;

        return $name && $this->impersonator_user_id ? $name.' (oleh Super Admin)' : $name;
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
