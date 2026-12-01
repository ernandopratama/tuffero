<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Permintaan data pribadi pelanggan (D-186, UU PDP): `export` (salinan data) atau `erase` (hapus akun).
 *
 * @property CarbonInterface $due_at
 * @property CarbonInterface|null $export_expires_at
 * @property CarbonInterface|null $completed_at
 */
class PrivacyRequest extends Model
{
    use HasPublicId;

    public const EXPORT = 'export';

    public const ERASE = 'erase';

    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const REJECTED = 'rejected';

    /** Tenggat bawaan (hari kalender). Perlu dicek ahli hukum terhadap UU PDP. */
    public const DUE_DAYS = 3;

    public const EXPORT_DAYS = 7;

    protected $fillable = ['user_id', 'customer_label', 'type', 'channel', 'note', 'recorded_by_user_id', 'status', 'decided_by_user_id', 'decision_note', 'export_path', 'export_expires_at', 'due_at', 'completed_at'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'export_expires_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function downloadable(): bool
    {
        return $this->type === self::EXPORT && $this->status === self::COMPLETED && $this->export_path && $this->export_expires_at?->isFuture();
    }
}
