<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Link preview Studio Video (5 Des 2026): siapa pun yang memegang token bisa menonton video terbaru dan memberi komentar tanpa
 * login, sampai `expires_at` atau dicabut. Hanya hash token yang dicari; token terenkripsi untuk disalin ulang pembuatnya.
 *
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $revoked_at
 */
class StudioVideoLink extends Model
{
    use HasPublicId;

    public const VALID_DAYS = 7;

    public const MAX_COMMENTS = 5;

    /** Link aktif per video, supaya kuota komentar tidak bisa dilipatgandakan tanpa batas. */
    public const MAX_ACTIVE = 5;

    protected $fillable = [];

    protected $hidden = ['token', 'token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['token' => 'encrypted', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    public function url(): string
    {
        return url('/lihat/'.$this->token);
    }

    /** @return BelongsTo<StudioVideo, $this> */
    public function studioVideo(): BelongsTo
    {
        return $this->belongsTo(StudioVideo::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return HasMany<StudioVideoLinkComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(StudioVideoLinkComment::class)->orderBy('id');
    }
}
