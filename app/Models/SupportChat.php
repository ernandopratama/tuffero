<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Percakapan pelanggan dengan CS di website (D-283). Alurnya ada di SupportChatService.
 *
 * @property CarbonInterface|null $waiting_since
 * @property CarbonInterface $last_message_at
 * @property CarbonInterface|null $closed_at
 */
#[Hidden(['guest_token_hash'])]
class SupportChat extends Model
{
    use HasPublicId;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['waiting_since' => 'datetime', 'reminded_at' => 'datetime', 'last_message_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function customerName(): string
    {
        return (string) ($this->user->name ?? $this->guest_name ?? 'Pelanggan');
    }

    /** Pesanan bernomor ini, hanya bila milik akun atau kontak percakapan ini. */
    public function ownOrder(string $number): ?Order
    {
        if ($this->user_id === null) {
            return Order::findForContact($number, (string) $this->guest_contact);
        }

        return Order::where('order_number', strtoupper(trim($number)))->where('user_id', $this->user_id)->first();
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
