<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * @property CarbonInterface $due_at
 * @property CarbonInterface|null $validated_at
 * @property CarbonInterface|null $store_approved_at
 * @property CarbonInterface|null $owner_approved_at
 * @property CarbonInterface|null $rejected_at
 * @property CarbonInterface|null $refunded_at
 */
#[Fillable(['request_number', 'reason', 'reason_code', 'channel', 'status', 'due_at'])]
class OrderCancellationRequest extends Model
{
    use HasPublicId;

    public const SUBMITTED = 'submitted';

    public const VALIDATED = 'validated';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const REFUNDED = 'refunded';

    /** Status yang masih berjalan dan menahan pengiriman. */
    public const OPEN = [self::SUBMITTED, self::VALIDATED];

    /** Pilihan alasan di form pelanggan; label Indonesia untuk admin (teks pelanggan di lang/{id,en}/store.php). */
    public const REASONS = [
        'wrong_item' => 'Salah pilih produk atau jumlah',
        'change_address' => 'Ubah alamat atau penerima',
        'change_payment' => 'Ubah voucher atau metode bayar',
        'too_long' => 'Estimasi terlalu lama',
        'changed_mind' => 'Tidak jadi membeli',
        'other' => 'Lainnya',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'validated_at' => 'datetime',
            'store_approved_at' => 'datetime',
            'owner_approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'refunded_at' => 'datetime',
            'auto_refund_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return MorphMany<AdminComment, $this> */
    public function comments(): MorphMany
    {
        return $this->morphMany(AdminComment::class, 'commentable');
    }

    /** @return MorphMany<FollowUp, $this> */
    public function followUps(): MorphMany
    {
        return $this->morphMany(FollowUp::class, 'followable');
    }

    /** @return MorphMany<CustomerEmail, $this> */
    public function customerEmails(): MorphMany
    {
        return $this->morphMany(CustomerEmail::class, 'emailable');
    }
}
