<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Template balasan CS. Variabel hanya nama dan nomor (tanpa alamat, email, atau nominal), diisi di ReplyTemplateService.
 */
#[Fillable(['title', 'body', 'scope', 'sort_order', 'is_active'])]
class ReplyTemplate extends Model
{
    use HasPublicId;

    public const ANY = 'any';

    // `return` = Retur & Tukar (kirim ulang, tukar produk, voucher), terpisah dari `refund` yang berujung uang kembali (D-251).
    public const SCOPES = [self::ANY, 'chat', 'order', 'refund', 'return', 'cancellation'];

    /** Variabel yang boleh dipakai di teks template. */
    public const VARIABLES = ['nama', 'no_pesanan', 'resi', 'status', 'no_refund', 'no_pengajuan'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
