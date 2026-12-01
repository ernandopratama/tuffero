<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Permintaan persetujuan dua orang (D-186). Perubahan baru dijalankan setelah disetujui akun lain yang memegang
 * `approvals.decide`; pengaju tidak bisa menyetujui permintaannya sendiri. Batal otomatis setelah 72 jam.
 *
 * @property array<string, mixed> $payload
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $decided_at
 */
class ApprovalRequest extends Model
{
    use HasPublicId;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const EXPIRED = 'expired';

    public const FAILED = 'failed';

    protected $fillable = ['type', 'subject_type', 'subject_id', 'payload', 'summary', 'requested_by_user_id', 'status', 'decided_by_user_id', 'decision_note', 'error', 'decided_at', 'expires_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'decided_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
