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
 * Percakapan pelanggan dengan CS di website (D-283). Alurnya ada di SupportChatService.
 *
 * @property CarbonInterface|null $waiting_since
 * @property CarbonInterface|null $refund_requested_at
 * @property CarbonInterface $last_message_at
 * @property CarbonInterface|null $closed_at
 */
#[Hidden(['guest_token_hash'])]
class SupportChat extends Model
{
    use HasPublicId;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const REFUND = 'refund';

    /** Perihal yang dipilih pelanggan sebelum chat (D-293). */
    public const TOPICS = [self::REFUND, 'order', 'payment', 'product', 'other'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['waiting_since' => 'datetime', 'refund_requested_at' => 'datetime', 'reminded_at' => 'datetime', 'last_message_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function customerName(): string
    {
        return (string) ($this->user->name ?? $this->guest_name ?? 'Pelanggan');
    }

    /** Pesanan bernomor ini, hanya bila milik akun atau kontak percakapan ini. */
    public function ownOrder(string $number): ?Order
    {
        return $this->ownOrders()->where('order_number', strtoupper(trim($number)))->first();
    }

    /**
     * Pesanan akun ini beserta pesanan tamu dengan email atau nomor HP akun yang sudah terverifikasi. Untuk tamu: pesanan dengan kontak
     * yang ia ketik, yang belum tentu miliknya (lihat SupportChatService::ownerProven).
     *
     * @return Builder<Order>
     */
    public function ownOrders(): Builder
    {
        $user = $this->user;
        $contacts = $user
            ? array_filter([$user->email_verified_at ? $user->email : null, $user->phone_verified_at ? $user->phone : null])
            : array_filter([$this->guest_contact]);

        return Order::query()->where(function (Builder $query) use ($user, $contacts) {
            // Tanpa akun dan tanpa kontak tidak ada pesanan yang cocok.
            $query->whereRaw('1 = 0');
            if ($user) {
                $query->orWhere('user_id', $user->id);
            }
            foreach ($contacts as $contact) {
                $query->orWhere(fn (Builder $guest) => $guest->when($user, fn (Builder $own) => $own->whereNull('user_id'))
                    ->where(str_contains($contact, '@') ? 'customer_email' : 'customer_phone', strtolower($contact)));
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<SupportChatMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportChatMessage::class);
    }
}
