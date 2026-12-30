<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu pesan chat CS (D-283). `body` teks mentah: selalu ditampilkan sebagai teks, tidak pernah sebagai HTML.
 *
 * @property string|null $photo_path
 */
class SupportChatMessage extends Model
{
    public const CUSTOMER = 'customer';

    public const STAFF = 'staff';

    public const SYSTEM = 'system';

    public const REFUND_FORM = 'refund_form';

    public const WHATSAPP = 'whatsapp';

    /** Kartu pesanan dari CS (D-295): `body` = nomor pesanan. */
    public const ORDER = 'order';

    /** Kartu produk dari CS (D-296): `body` = SKU. */
    public const PRODUCT = 'product';

    public const PHOTO = 'photo';

    /** Perihal pilihan pelanggan (D-293): `body` = perihal, diikuti nomor pesanan bila ada. */
    public const TOPIC = 'topic';

    /** Kabar otomatis pengajuan (D-293): `body` = nomor pengajuan, kunci pesan `customer_mail`, dan urutannya bila bisa berulang. */
    public const REFUND_UPDATE = 'refund_update';

    /** Kunci kabar gabungan "diterima dan resi siap" (D-294): `body` diakhiri ID kartu "diterima" yang digantikan. */
    public const SUBMITTED_LABEL = 'submitted_label';

    protected $guarded = ['id'];

    /** Jalur berkas tidak pernah dikirim ke browser; foto dibuka lewat endpoint yang memeriksa pemiliknya. */
    protected $hidden = ['photo_path'];

    /** Kartu lama yang harus hilang dari jendela chat yang sedang terbuka. */
    public function replacedId(): ?int
    {
        $parts = explode(' ', (string) $this->body);

        return $this->type === self::REFUND_UPDATE && ($parts[1] ?? '') === self::SUBMITTED_LABEL ? (int) ($parts[3] ?? 0) : null;
    }

    /** @return BelongsTo<SupportChat, $this> */
    public function chat(): BelongsTo
    {
        return $this->belongsTo(SupportChat::class, 'support_chat_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
