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

    public const PHOTO = 'photo';

    protected $guarded = ['id'];

    /** Jalur berkas tidak pernah dikirim ke browser; foto dibuka lewat endpoint yang memeriksa pemiliknya. */
    protected $hidden = ['photo_path'];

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
