<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Data pelajaran AI khusus VO Generator: contoh naskah bagus per gaya, gaya bahasa brand, dan kata yang dipakai atau
 * dilarang. Dikelola Pemilik, Admin Toko, dan Super Admin (`vo_knowledge.manage`); Marketing hanya melihat. Isinya dikirim
 * ke model sebagai data, bukan perintah (lihat VoScriptGenerator). Tidak ada hapus: yang tak dipakai dinonaktifkan.
 */
#[Fillable(['brand', 'kind', 'style', 'title', 'body', 'is_active', 'sort_order', 'user_id'])]
class VoKnowledgeItem extends Model
{
    use HasPublicId;

    public const EXAMPLE = 'contoh';

    public const VOICE = 'gaya';

    public const USE = 'dipakai';

    public const AVOID = 'dilarang';

    public const KINDS = [
        self::EXAMPLE => 'Contoh naskah',
        self::VOICE => 'Gaya bahasa brand',
        self::USE => 'Kata dan istilah dipakai',
        self::AVOID => 'Kata dilarang',
    ];

    public const MAX_BODY = 2000;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
