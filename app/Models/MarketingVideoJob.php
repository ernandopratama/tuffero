<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu versi produksi video dari draf Marketing (D-166) atau Studio Video (D-167), dikerjakan pekerja di laptop editor. Semua perubahan lewat VideoProductionService.
 *
 * @property CarbonInterface|null $claimed_at
 * @property CarbonInterface|null $heartbeat_at
 * @property CarbonInterface|null $finished_at
 * @property array<string, mixed>|null $ai_usage
 * @property array<string, mixed>|null $storyboard
 * @property CarbonInterface|null $storyboard_approved_at
 */
class MarketingVideoJob extends Model
{
    use HasPublicId;

    public const GENERATE = 'generate';

    public const REVISE = 'revise';

    public const FINAL = 'final';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    /** Preview siap ditinjau Marketing. */
    public const REVIEW = 'review';

    /** Pekerja berhenti dan menunggu jawaban Marketing (keputusan atau biaya). */
    public const NEEDS_INPUT = 'needs_input';

    /** D-211: storyboard Rekaman staf menunggu persetujuan pembuat video; pekerja sudah berhenti, belum ada render. */
    public const STORYBOARD = 'storyboard';

    public const FAILED = 'failed';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    /** Pekerjaan yang masih memegang draf: tidak boleh ada dua sekaligus. */
    public const ACTIVE = [self::QUEUED, self::RUNNING, self::NEEDS_INPUT];

    /** Tahap yang dilaporkan pekerja, urutan sama dengan sisi kubus loader di dashboard. */
    public const STAGES = ['antre', 'naskah', 'gambar', 'suara', 'render', 'unggah'];

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['claimed_at' => 'datetime', 'heartbeat_at' => 'datetime', 'finished_at' => 'datetime', 'progress' => 'integer', 'version' => 'integer', 'ai_cost_usd' => 'decimal:4', 'ai_usage' => 'array', 'storyboard' => 'array', 'storyboard_approved_at' => 'datetime'];
    }

    /** @return BelongsTo<MarketingDraft, $this> */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(MarketingDraft::class, 'marketing_draft_id');
    }

    /** @return BelongsTo<StudioVideo, $this> */
    public function studioVideo(): BelongsTo
    {
        return $this->belongsTo(StudioVideo::class);
    }

    /** Draf Marketing atau Studio Video pemilik pekerjaan ini. */
    public function subject(): MarketingDraft|StudioVideo
    {
        return $this->studio_video_id ? $this->studioVideo : $this->draft;
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }
}
