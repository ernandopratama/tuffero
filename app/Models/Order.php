<?php

namespace App\Models;

use App\Http\Requests\Store\CheckoutRequest;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * @property array<string, string> $shipping_address
 * @property CarbonInterface $created_at
 * @property CarbonInterface|null $paid_at
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $held_at
 * @property CarbonInterface|null $cancel_requested_at
 * @property int $payment_attempt
 * @property-read Shipment|null $shipment
 * @property-read int $unreviewed_count hanya ada bila dimuat lewat withCount (Pesanan Saya)
 */
#[Fillable([
    'user_id', 'public_ref', 'order_number', 'access_token_hash', 'idempotency_key', 'warehouse_id',
    'customer_name', 'customer_email', 'customer_phone', 'customer_phone_verified_at', 'customer_verification', 'locale', 'shipping_address', 'ip_address', 'shipping_courier', 'shipping_service',
    'status', 'payment_status', 'shipping_status', 'subtotal', 'discount_total', 'voucher_code', 'voucher_code_2', 'shipping_voucher_code', 'shipping_fee', 'shipping_discount', 'total', 'expires_at',
    'review_due_at', 'reviewed_at', 'reviewed_by', 'review_note',
])]
#[Hidden(['access_token_hash', 'idempotency_key'])]
class Order extends Model
{
    public const PENDING_PAYMENT = 'pending_payment';

    /** Total belum dibayar satu nomor HP mencapai batas: menunggu persetujuan Admin Toko sebelum bisa dibayar (D-132). */
    public const AWAITING_APPROVAL = 'awaiting_approval';

    public const REJECTED = 'rejected';

    public const EXPIRED = 'expired';

    public const PAID = 'paid';

    public const PROCESSING = 'processing';

    public const SHIPPED = 'shipped';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const REFUNDED = 'refunded';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shipping_address' => 'array',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'payment_attempt' => 'integer',
            'review_due_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'held_at' => 'datetime',
            'customer_phone_verified_at' => 'datetime',
        ];
    }

    /**
     * Pesanan bertanda tinjau (total Rp1 juta ke atas, D-132) yang belum ditinjau Admin Toko dan belum ditutup.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->whereNotNull('review_due_at')->whereNull('reviewed_at')
            ->whereNotIn('status', [self::EXPIRED, self::CANCELLED, self::REJECTED, self::REFUNDED]);
    }

    /**
     * Pesanan kedaluwarsa atau dibatalkan sebelum bayar yang kemudian menerima pembayaran (settlement atau capture). OrderStatusService::markPaid
     * tidak mengubahnya dan staf toko diberi tahu; dana harus dikembalikan manual. Pesanan yang sudah masuk alur refund berstatus
     * refund_pending atau refunded, jadi tidak ikut terhitung.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeLatePaymentClosed(Builder $query): Builder
    {
        return $query->whereIn('status', [self::EXPIRED, self::CANCELLED])
            ->whereIn('payment_status', ['expired', 'cancelled'])
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('payment_events')
                ->whereColumn('payment_events.order_id', 'orders.id')
                ->whereIn('payment_events.transaction_status', ['settlement', 'capture']));
    }

    /**
     * Tanda pengajuan batal terbuka (hold otomatis) untuk daftar pesanan, tanpa query per baris.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeWithHold(Builder $query): Builder
    {
        return $query->withExists(['cancellationRequests as has_open_cancellation' => fn ($q) => $q->whereIn('status', OrderCancellationRequest::OPEN)]);
    }

    /**
     * Hold pesanan: otomatis dari pengajuan batal yang terbuka, manual dari staf (`held_at`). Null bila tidak ditahan.
     *
     * @return array{auto: bool, manual: bool}|null
     */
    public function hold(): ?array
    {
        $auto = (bool) ($this->has_open_cancellation ?? $this->cancellationRequests()->whereIn('status', OrderCancellationRequest::OPEN)->exists());
        $manual = $this->held_at !== null;

        return $auto || $manual ? ['auto' => $auto, 'manual' => $manual] : null;
    }

    /** @return BelongsTo<User, $this> */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'held_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return HasOne<Shipment, $this> */
    public function shipment(): HasOne
    {
        return $this->hasOne(Shipment::class);
    }

    /** @return HasMany<OrderCancellationRequest, $this> */
    public function cancellationRequests(): HasMany
    {
        return $this->hasMany(OrderCancellationRequest::class);
    }

    /**
     * Jalan, kecamatan, kota, provinsi dalam satu baris, tanpa kode pos, nama, dan telepon.
     *
     * @param  array<string, mixed>|null  $address
     */
    public static function addressLine(?array $address): string
    {
        return implode(', ', array_filter([$address['street'] ?? null, $address['district'] ?? null, $address['city'] ?? null, $address['province'] ?? null]));
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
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

    /** Pembatalan hanya sebelum pesanan diserahkan ke kurir (D-043). */
    /** Belum dibayar: pelanggan boleh membatalkan sendiri tanpa persetujuan (D-138). */
    public function isUnpaid(): bool
    {
        return in_array($this->status, [self::AWAITING_APPROVAL, self::PENDING_PAYMENT], true);
    }

    /** Batas ganti metode bayar per pesanan, supaya satu pesanan tidak membuat transaksi Midtrans tanpa batas. */
    public const MAX_PAYMENT_ATTEMPTS = 5;

    /** order_id di Midtrans: nomor pesanan, berakhiran -2, -3, dst. setelah ganti metode bayar. */
    public function midtransOrderId(): string
    {
        return $this->payment_attempt > 0 ? $this->order_number.'-'.($this->payment_attempt + 1) : $this->order_number;
    }

    /** Ganti metode bayar (Midtrans saja): transaksi sudah dibuat, masih bisa dibayar, tidak sedang dibatalkan, dan batas belum tercapai. */
    public function canChangePaymentMethod(): bool
    {
        return $this->status === self::PENDING_PAYMENT && $this->snap_token !== null && $this->cancel_requested_at === null
            && $this->payment_attempt + 1 < self::MAX_PAYMENT_ATTEMPTS
            && ($this->payment_gateway ?? 'midtrans') === 'midtrans' && $this->expires_at?->isAfter(now()->addMinute()) === true;
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, [self::AWAITING_APPROVAL, self::PENDING_PAYMENT, self::PAID, self::PROCESSING], true);
    }

    /**
     * Rute admin `{order}` memakai UUID `public_ref`, bukan ID angka (D-143). `public_ref` bukan token akses: toko tetap
     * memeriksa sesi atau token pesanan, admin tetap memeriksa izin.
     */
    public function getRouteKeyName(): string
    {
        return 'public_ref';
    }

    /** Tautan penilaian tanpa masuk (D-264), berlaku 30 hari. Tanda tangan relatif supaya beda host (www) tidak membatalkannya. */
    public function reviewUrl(string $locale): string
    {
        return url(URL::temporarySignedRoute('review.guest', now()->addDays(30), ['ref' => $this->public_ref, 'lang' => $locale], false));
    }

    /** Tautan di pesan otomatis (D-272): langsung ke status pesanan tanpa data pribadi, berlaku 30 hari. */
    public function statusUrl(string $locale): string
    {
        return url(URL::temporarySignedRoute('order.open', now()->addDays(30), ['ref' => $this->public_ref, 'lang' => $locale], false));
    }

    /** Cek Pesanan dengan nomor pesanan terisi; data tetap butuh nomor HP atau email yang cocok (D-050, D-262). */
    public function lookupUrl(string $locale): string
    {
        return url('/cek-pesanan').'?lang='.$locale.'&no='.rawurlencode($this->order_number);
    }

    /**
     * Pesanan hanya ditemukan bila nomor dan kontak (email atau HP) cocok. Dipakai Cek Pesanan dan chat (AUTH-14).
     */
    public static function findForContact(string $orderNumber, string $contact): ?self
    {
        $contact = trim($contact);
        $order = self::where('order_number', strtoupper(trim($orderNumber)))->first();

        $matches = $order && (str_contains($contact, '@')
            ? hash_equals($order->customer_email, strtolower($contact))
            : hash_equals($order->customer_phone, CheckoutRequest::normalizePhone($contact)));

        return $matches ? $order : null;
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<StockReservation, $this> */
    public function reservations(): HasMany
    {
        return $this->hasMany(StockReservation::class);
    }

    /** @return HasMany<OrderStatusHistory, $this> */
    public function histories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }
}
