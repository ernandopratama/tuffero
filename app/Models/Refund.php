<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Pengajuan refund atau retur (D-031, D-097). Alur dan aturannya ada di RefundService.
 *
 * @property CarbonInterface $due_at
 * @property CarbonInterface|null $contacted_at
 * @property CarbonInterface|null $decided_at
 * @property CarbonInterface|null $refunded_at
 * @property list<array{path: string, mime: string}>|null $evidence_files
 */
#[Hidden(['idempotency_key', 'ip_address', 'user_agent', 'evidence_files'])]
class Refund extends Model
{
    /** Rute admin `{refund}` memakai UUID `public_ref`, bukan ID angka (D-143). Bukan token akses. */
    public function getRouteKeyName(): string
    {
        return 'public_ref';
    }

    public const SUBMITTED = 'submitted';

    public const AWAITING_EVIDENCE = 'awaiting_evidence';

    public const UNDER_REVIEW = 'under_review';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const REFUNDED = 'refunded';

    public const CANCELLED = 'cancelled';

    /** Belum diputuskan: masih bisa ditolak atau dibatalkan. */
    public const OPEN = [self::SUBMITTED, self::AWAITING_EVIDENCE, self::UNDER_REVIEW];

    /** Dihitung sebagai jumlah barang yang sudah diklaim; yang ditolak atau dibatalkan dibebaskan lagi. */
    public const CLAIMING = [self::SUBMITTED, self::AWAITING_EVIDENCE, self::UNDER_REVIEW, self::APPROVED, self::REFUNDED];

    /** Jenis masalah. `return_unopened` adalah retur produk utuh (D-097, tidak bisa diajukan lagi sejak D-246); selebihnya klaim barang bermasalah (D-043). */
    public const REASONS = ['damaged', 'wrong_item', 'missing_item', 'not_fit_for_consumption', 'return_unopened', 'other'];

    /** Jenis yang masih bisa diajukan pelanggan. Retur produk utuh dihapus (D-246); pengajuan lama tetap diproses. */
    public const NEW_REASONS = ['damaged', 'wrong_item', 'missing_item', 'not_fit_for_consumption', 'other'];

    /** Pilihan pelanggan: dana dikembalikan, kirim ulang barang (untuk salah kirim berarti tukar ke produk yang benar), atau voucher pengganti. */
    public const CHOICES = ['refund', 'resend', 'voucher'];

    /** Pilihan yang ditawarkan di form per jenis masalah (D-246). CS tetap bisa mengubahnya setelah bicara dengan pelanggan. */
    public const CHOICES_BY_REASON = [
        'damaged' => ['refund', 'resend', 'voucher'],
        'not_fit_for_consumption' => ['refund', 'resend', 'voucher'],
        'wrong_item' => ['resend', 'refund'],
        'missing_item' => ['resend', 'refund'],
        'other' => ['refund', 'resend', 'voucher'],
    ];

    /** Jenis yang barangnya makanan rusak: pelanggan wajib menyatakan paham cara membungkus sebelum mengajukan (D-246). */
    public const PACKING_REASONS = ['damaged', 'not_fit_for_consumption'];

    /** Jenis yang barangnya wajib dikirim balik sebelum dana atau produk pengganti diproses (D-246). */
    public const SEND_BACK_REASONS = ['wrong_item', 'damaged', 'not_fit_for_consumption'];

    /** D-249: pilihan yang tampil di menu Retur & Tukar; `refund` di menu Refund. */
    public const REPLACEMENT_CHOICES = ['resend', 'voucher'];

    public const RETURN_REASON = 'return_unopened';

    /** Jenis masalah yang kesalahannya ada di Tuffero, sehingga ongkir yang dibayar pelanggan ikut dikembalikan bila pemutus refund memilihnya. */
    public const SHIPPING_REASONS = ['wrong_item', 'missing_item'];

    protected $guarded = [];

    /** Yang diberikan ke pelanggan, untuk teks staf: dana untuk refund; produk pengganti, kirim ulang, atau voucher untuk Retur & Tukar (D-251). */
    public function outcomeLabel(): string
    {
        return match ($this->customer_choice) {
            'voucher' => 'voucher',
            'resend' => $this->reason_type === 'wrong_item' ? 'produk pengganti' : 'barang kirim ulang',
            default => 'dana',
        };
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'terms_accepted_at' => 'datetime',
            'due_at' => 'datetime',
            'contacted_at' => 'datetime',
            'decided_at' => 'datetime',
            'refunded_at' => 'datetime',
            'evidence_received_at' => 'datetime',
            'auto_refund_at' => 'datetime',
            'evidence_files' => 'array',
            'goods_back_required' => 'boolean',
        ];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Lewat batas proses dan belum selesai (hanya penanda, tidak mengubah apa pun). */
    public function isOverdue(): bool
    {
        return in_array($this->status, [...self::OPEN, self::APPROVED], true) && $this->due_at->isPast();
    }

    /** Yang diterima pelanggan: nilai barang (disetujui, atau diminta bila belum diputuskan) + ongkir pesanan yang ikut - ongkir retur (D-239). */
    public function totalRefund(): int
    {
        return ($this->approved_amount ?? $this->requested_amount) + $this->shipping_amount - $this->return_fee;
    }

    /**
     * Alasan dana atau produk pengganti belum boleh diberikan, atau null bila boleh. Dengan resi Tuffero (D-239), gudang yang
     * menyatakan barang sesuai. Tanpa resi (saklar mati, pelanggan kirim sendiri), staf wajib menyatakan barang sudah tiba (D-246).
     */
    public function goodsBackProblem(bool $confirmed): ?string
    {
        if ($this->returnShipment) {
            return $this->returnShipment->isGood() ? null : 'Barang retur belum diterima dan diperiksa gudang.';
        }

        return $this->goods_back_required && ! $confirmed ? 'Pastikan barang yang dikirim balik sudah tiba di gudang dan sesuai.' : null;
    }

    /**
     * Disetujui dan boleh diselesaikan CS: tanpa pengiriman balik, atau barangnya sudah diperiksa dan sesuai (D-239).
     *
     * @param  Builder<Refund>  $query
     */
    public function scopePayable(Builder $query): void
    {
        $query->where('status', self::APPROVED)->whereDoesntHave('returnShipment', fn (Builder $return) => $return->whereNull('received_condition')->orWhere('received_condition', '<>', 'good'));
    }

    /** Satu baris riwayat pengajuan, lewat relasi pesanan supaya order_id terisi; refund_id menandainya milik pengajuan. */
    public function logHistory(?string $from, string $to, string $source, ?int $actorId, ?string $reason): void
    {
        $this->order->histories()->create([
            'refund_id' => $this->id,
            'status_type' => 'refund',
            'from_status' => $from,
            'to_status' => $to,
            'source' => $source,
            'actor_user_id' => $actorId,
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
        ]);
    }

    /** @return HasOne<RefundReturn, $this> */
    public function returnShipment(): HasOne
    {
        return $this->hasOne(RefundReturn::class);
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

    /** @return HasMany<RefundItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(RefundItem::class);
    }

    /** @return HasMany<OrderStatusHistory, $this> */
    public function histories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->where('status_type', 'refund');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
