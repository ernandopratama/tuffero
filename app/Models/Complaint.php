<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Laporan masalah pelanggan yang dicatat CS (D-282, D-292). Alurnya ada di ComplaintService.
 *
 * @property CarbonInterface $reported_at
 * @property CarbonInterface $due_at
 * @property CarbonInterface|null $opened_at
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $closed_at
 */
#[Hidden(['ip_address'])]
class Complaint extends Model
{
    use HasPublicId;

    public const WAITING = 'waiting';

    /** Form pengajuan dibuka CS dan berlaku sampai `expires_at`. */
    public const OPENED = 'opened';

    public const CLOSED = 'closed';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reported_at' => 'datetime', 'due_at' => 'datetime', 'overdue_notified_at' => 'datetime', 'opened_at' => 'datetime', 'expires_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function isUsable(): bool
    {
        return $this->status === self::OPENED && $this->expires_at?->isFuture() === true;
    }

    public function isExpired(): bool
    {
        return $this->status === self::OPENED && ! $this->isUsable();
    }

    public function isOverdue(): bool
    {
        return $this->status === self::WAITING && $this->due_at->isPast();
    }

    /**
     * Masih berjalan: menunggu CS, atau formnya terbuka dan belum kedaluwarsa. Paling banyak satu per pesanan.
     *
     * @param  Builder<Complaint>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->where('status', self::WAITING)
            ->orWhere(fn (Builder $open) => $open->where('status', self::OPENED)->where('expires_at', '>', now())));
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** @return BelongsTo<User, $this> */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
