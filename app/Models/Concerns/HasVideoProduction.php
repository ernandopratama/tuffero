<?php

namespace App\Models\Concerns;

use App\Models\CaptionGeneration;
use App\Models\MarketingVideoJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Subjek produksi video (D-166, D-167): draf Marketing atau Studio Video. Kolom bersama: `final_video_path`, `final_video_size`,
 * `final_cover_path`, `final_uploaded_at`, `video_approved_by_user_id`, `video_approved_at`, `caption_generation_id`,
 * `caption_error`, `video_tool`, `video_style`. Kelas pemakai menentukan kunci asing di antrean dan identitas subjek.
 */
trait HasVideoProduction
{
    /** Kolom kunci asing subjek ini di `marketing_video_jobs`. */
    abstract public static function videoJobKey(): string;

    /** Awalan audit log, folder penyimpanan, dan URL admin. */
    abstract public function videoAuditPrefix(): string;

    abstract public function videoStoragePrefix(): string;

    abstract public function videoApiBase(): string;

    /** Nama berkas unduhan tanpa ekstensi, mis. `draf-12` atau `studio-3`. */
    abstract public function videoFileName(): string;

    /** @return list<string> peran yang diberi tahu (preview siap, bertanya, gagal, final siap) */
    abstract public function videoNotifyRoles(): array;

    /** @return HasMany<MarketingVideoJob, $this> */
    public function videoJobs(): HasMany
    {
        return $this->hasMany(MarketingVideoJob::class, static::videoJobKey())->orderBy('version');
    }

    /** @return BelongsTo<CaptionGeneration, $this> */
    public function captionGeneration(): BelongsTo
    {
        return $this->belongsTo(CaptionGeneration::class);
    }

    /** @return BelongsTo<User, $this> */
    public function videoApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'video_approved_by_user_id');
    }

    /**
     * Keadaan produksi video untuk dashboard: `idle` (belum dibuat), `queued`, `working`, `storyboard` (D-211, menunggu pembuat), `review`, `needs_input`, `failed`,
     * `finalizing` (hasil disetujui, render final berjalan), `final_ready`, atau `final_deleted` (final dihapus otomatis setelah
     * masa simpan, D-170). Pekerjaan yang dibatalkan dilewati.
     */
    public function videoState(): string
    {
        if ($this->final_deleted_at) {
            return 'final_deleted';
        }
        if ($this->final_video_path) {
            return 'final_ready';
        }
        $job = $this->videoJobs->reject(fn (MarketingVideoJob $job) => $job->status === MarketingVideoJob::CANCELLED)->last();
        if (! $job) {
            return 'idle';
        }
        if ($job->kind === MarketingVideoJob::FINAL && $job->status !== MarketingVideoJob::FAILED && $job->status !== MarketingVideoJob::NEEDS_INPUT) {
            return 'finalizing';
        }

        return match ($job->status) {
            MarketingVideoJob::QUEUED => 'queued',
            MarketingVideoJob::RUNNING => 'working',
            MarketingVideoJob::STORYBOARD => 'storyboard',
            MarketingVideoJob::REVIEW => 'review',
            MarketingVideoJob::NEEDS_INPUT => 'needs_input',
            MarketingVideoJob::FAILED => 'failed',
            default => 'idle',
        };
    }
}
