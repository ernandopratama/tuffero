<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Koneksi API resmi satu akun media sosial Tuffero (OQ-31, D-216). Token terenkripsi di database dan disembunyikan dari
 * serialisasi; jangan pernah mengirimnya ke browser, log, atau Hermes.
 *
 * @property string $platform
 * @property string $account_id
 * @property string|null $username
 * @property string $access_token
 * @property string|null $refresh_token
 * @property Carbon|null $token_expires_at
 * @property Carbon|null $refresh_expires_at
 * @property string $status
 * @property Carbon|null $last_synced_at
 * @property string|null $last_error
 */
#[Fillable(['platform', 'account_id', 'username', 'access_token', 'refresh_token', 'token_expires_at', 'refresh_expires_at', 'scopes', 'status', 'last_synced_at', 'last_error', 'connected_by_user_id'])]
#[Hidden(['access_token', 'refresh_token'])]
class SocialConnection extends Model
{
    use HasPublicId;

    public const ACTIVE = 'active';

    /** Token ditolak platform; perlu dihubungkan ulang. */
    public const EXPIRED = 'expired';

    /** Gagal sementara (jaringan, batas permintaan, respons tak terduga); dicoba lagi di jadwal berikutnya. */
    public const ERROR = 'error';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }
}
