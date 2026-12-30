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
 * @property CarbonInterface|null $goods_waived_at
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

    /** Belum selesai, termasuk yang sudah disetujui tetapi dana atau penggantinya belum diberikan. */
    public const ACTIVE = [...self::OPEN, self::APPROVED];

    /** Dihitung sebagai jumlah barang yang sudah diklaim; yang ditolak atau dibatalkan dibebaskan lagi. */
    public const CLAIMING = [self::SUBMITTED, self::AWAITING_EVIDENCE, self::UNDER_REVIEW, self::APPROVED, self::REFUNDED];

    /** Jenis masalah. `return_unopened` adalah retur produk utuh (D-097, ditutup D-246, dibuka lagi D-270); selebihnya klaim barang bermasalah (D-043). */
    public const REASONS = ['damaged', 'wrong_item', 'missing_item', 'not_fit_for_consumption', 'return_unopened', 'other'];

    /** Jenis yang bisa diajukan pelanggan. */
    public const NEW_REASONS = self::REASONS;

    /** Pilihan pelanggan: dana dikembalikan, kirim ulang barang (untuk salah kirim berarti tukar ke produk yang benar), atau voucher pengganti. */
    public const CHOICES = ['refund', 'resend', 'voucher'];

    /** Pilihan yang ditawarkan di form per jenis masalah (D-246). CS tetap bisa mengubahnya setelah bicara dengan pelanggan. */
    public const CHOICES_BY_REASON = [
        'damaged' => ['refund', 'resend', 'voucher'],
        'not_fit_for_consumption' => ['refund', 'resend', 'voucher'],
        'wrong_item' => ['resend', 'refund'],
        'missing_item' => ['resend', 'refund'],
        'other' => ['refund', 'resend', 'voucher'],
        'return_unopened' => ['refund'],
    ];

    /** Jenis yang barangnya makanan rusak: pelanggan wajib menyatakan paham cara membungkus sebelum mengajukan (D-246). */
    public const PACKING_REASONS = ['damaged', 'not_fit_for_consumption'];

    /** Jenis yang barangnya wajib dikirim balik sebelum dana atau produk pengganti diproses (D-246, D-270). Hanya barang kurang yang cukup video. */
    public const SEND_BACK_REASONS = ['wrong_item', 'damaged', 'not_fit_for_consumption', 'other', 'return_unopened'];

    /** Jenis yang boleh dikecualikan Admin Toko dari kirim balik, per pengajuan dan dengan catatan (D-270). */
    public const WAIVABLE_REASONS = ['damaged', 'not_fit_for_consumption', 'other'];

    /** D-249: pilihan yang tampil di menu Retur & Tukar; `refund` di menu Refund. */
    public const REPLACEMENT_CHOICES = ['resend', 'voucher'];

    public const RETURN_REASON = 'return_unopened';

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
            'goods_waived_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Lewat batas proses dan belum selesai (hanya penanda, tidak mengubah apa pun). */
    public function isOverdue(): bool
    {
        return in_array($this->status, self::ACTIVE, true) && $this->due_at->isPast();
    }

    /**
     * Posisi barang yang wajib dikirim balik selama pengajuan disetujui; null bila tidak ada barang yang ditunggu.
     *
     * @return 'waiting'|'received'|'problem'|null
     */
    public function goodsStage(): ?string
    {
        if ($this->status !== self::APPROVED || ! $this->needsGoodsBack()) {
            return null;
        }

        return match ($this->returnShipment?->received_condition) {
            'good' => 'received',
            'problem' => 'problem',
            default => 'waiting',
        };
    }

    /** Yang diterima pelanggan: nilai barang (disetujui, atau diminta bila belum diputuskan) + ongkir pesanan yang ikut - ongkir retur (D-239). */
    public function totalRefund(): int
    {
        return ($this->approved_amount ?? $this->requested_amount) + $this->shipping_amount - $this->return_fee;
    }

    /**
     * Alasan dana atau produk pengganti belum boleh diberikan, atau null bila boleh. Barang harus diterima dan dinyatakan sesuai oleh
     * pemegang izin `refunds.receive`, dengan resi Tuffero maupun dikirim sendiri; hanya pengecualian Admin Toko yang melewatinya (D-270).
     */
    public function goodsBackProblem(): ?string
    {
        return ! $this->needsGoodsBack() || $this->returnShipment?->isGood() ? null : 'Barang retur belum diterima dan diperiksa gudang.';
    }

    /** Barangnya harus kembali ke Tuffero: wajib menurut jenisnya atau sudah punya pengiriman balik, dan tidak dikecualikan. */
    public function needsGoodsBack(): bool
    {
        return $this->goods_waived_at === null && ($this->goods_back_required || $this->returnShipment !== null);
    }

    /** Barangnya sedang atau sudah dikirim balik: disetujui, atau resinya terbit otomatis saat diajukan sebelum ada keputusan (D-294). */
    public function sendingBack(): bool
    {
        return $this->goods_waived_at === null && ($this->status === self::APPROVED || $this->hasEarlyLabel());
    }

    /** Resi terbit sebelum Admin Toko memutuskan (D-294); tetap benar setelah resinya kedaluwarsa supaya bisa diterbitkan ulang. */
    public function hasEarlyLabel(): bool
    {
        return $this->isOpen() && $this->goods_waived_at === null && $this->returnShipment?->issued_at !== null;
    }

    /** D-294: dengan resi otomatis, Admin Toko baru memutuskan setelah barang diperiksa dan sesuai. Resi yang batal atau kedaluwarsa tidak menahan. */
    public function decisionProblem(): ?string
    {
        $return = $this->returnShipment;

        return match (true) {
            ! $this->hasEarlyLabel() || $return->isGood() => null,
            $return->received_at !== null => 'Barang retur bermasalah. Tolak pengajuan, atau periksa ulang dan nyatakan barangnya sesuai.',
            in_array($return->status, RefundReturn::ISSUABLE, true) => null,
            default => 'Barang retur belum diterima dan diperiksa gudang.',
        };
    }

    /**
     * Pasangan query dari sendingBack().
     *
     * @param  Builder<Refund>  $query
     */
    public function scopeReturning(Builder $query): void
    {
        $query->whereNull('goods_waived_at')->where(fn (Builder $state) => $state->where('status', self::APPROVED)
            ->orWhere(fn (Builder $early) => $early->whereIn('status', self::OPEN)->whereHas('returnShipment', fn (Builder $return) => $return->whereNotNull('issued_at'))));
    }

    /**
     * Menunggu keputusan Admin Toko: pasangan query dari decisionProblem().
     *
     * @param  Builder<Refund>  $query
     */
    public function scopeDecidable(Builder $query): void
    {
        $query->where('status', self::UNDER_REVIEW)->where(fn (Builder $ready) => $ready->whereNotNull('goods_waived_at')
            ->orWhereDoesntHave('returnShipment', fn (Builder $return) => $return->whereNotNull('issued_at')
                ->where(fn (Builder $wait) => $wait->where('received_condition', 'problem')
                    ->orWhere(fn (Builder $moving) => $moving->whereNull('received_at')->whereNotIn('status', RefundReturn::ISSUABLE)))));
    }

    /** Admin Toko masih boleh mengecualikan kirim balik: bukti sudah lengkap, dana belum keluar, dan barang belum diterima. */
    public function canWaiveGoods(): bool
    {
        return in_array($this->status, [self::UNDER_REVIEW, self::APPROVED], true) && $this->evidence_status === 'received' && $this->needsGoodsBack()
            && in_array($this->reason_type, self::WAIVABLE_REASONS, true) && ! $this->returnShipment?->received_at;
    }

    /**
     * Disetujui dan boleh diselesaikan CS: tanpa pengiriman balik, dikecualikan (D-270), atau barangnya sudah diperiksa dan sesuai (D-239).
     *
     * @param  Builder<Refund>  $query
     */
    public function scopePayable(Builder $query): void
    {
        $query->where('status', self::APPROVED)->where(fn (Builder $ready) => $ready->whereNotNull('goods_waived_at')
            ->orWhereDoesntHave('returnShipment', fn (Builder $return) => $return->whereNull('received_condition')->orWhere('received_condition', '<>', 'good')));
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

    /**
     * Laporan ke CS yang membuka pengajuan ini (D-282); null untuk pengajuan sebelum aturan itu.
     *
     * @return BelongsTo<Complaint, $this>
     */
    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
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
