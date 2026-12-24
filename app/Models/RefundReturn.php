<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengiriman balik barang retur (D-239). Aturannya ada di RefundReturnService.
 *
 * @property string $collection_method
 * @property array<string, mixed> $pickup_address
 * @property CarbonInterface|null $issued_at
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $received_at
 * @property CarbonInterface|null $send_by
 */
class RefundReturn extends Model
{
    public const PENDING = 'pending';

    public const EXPIRED = 'expired';

    /** Tanpa resi Tuffero (saklar mati): pelanggan mengirim sendiri, jadi perjalanannya tidak terlacak (D-270). */
    public const SELF_SENT = 'self_sent';

    /** Cara paket sampai ke kurir (D-277); nilainya sama dengan `origin_collection_method` Biteship. */
    public const PICKUP = 'pickup';

    public const DROP_OFF = 'drop_off';

    /** Belum ada resi yang berlaku: Admin Toko boleh menerbitkan (lagi). */
    public const ISSUABLE = [self::PENDING, self::EXPIRED, 'cancelled', 'rejected', 'courier_not_found'];

    /** Resi berlaku dan paket belum diambil kurir: masih bisa dibatalkan atau kedaluwarsa. */
    public const WAITING_PICKUP = ['confirmed', 'scheduled', 'allocated', 'picking_up'];

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'pickup_address' => 'array',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'received_at' => 'datetime',
            'send_by' => 'datetime',
            'reminded_at' => 'datetime',
        ];
    }

    /** Resi bisa diunduh pelanggan: masih berlaku, sudah bernomor, dan barang belum diterima gudang. */
    public function labelReady(): bool
    {
        return $this->activeWaybill() !== null && $this->received_at === null;
    }

    /** Nomor resi yang berlaku atau sudah dipakai; tetap ada setelah barang diterima gudang, sebagai bukti kirim pelanggan. */
    public function activeWaybill(): ?string
    {
        return filled($this->waybill_id) && ! in_array($this->status, self::ISSUABLE, true) ? $this->waybill_id : null;
    }

    public function isGood(): bool
    {
        return $this->received_condition === 'good';
    }

    /** @return BelongsTo<Refund, $this> */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }

    /** @return BelongsTo<User, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }
}
