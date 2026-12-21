<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasVideoProduction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Draf konten AI Marketing (D-062, D-079). Marketing menyusun dan mengajukan, Pemilik atau Super Admin memutuskan,
 * publikasi tetap manual (BR-19): `posted` hanya penanda bahwa tim sudah memposting sendiri.
 *
 * @property CarbonInterface|null $scheduled_on
 * @property CarbonInterface|null $submitted_at
 * @property CarbonInterface|null $reviewed_at
 * @property string|null $post_url
 * @property CarbonInterface|null $posted_at
 * @property array<string, mixed>|null $storyboard
 * @property CarbonInterface|null $final_uploaded_at
 * @property CarbonInterface|null $final_deleted_at
 * @property int|null $video_base_version
 * @property string|null $voice
 */
// status, penulis, kolom keputusan, dan storyboard tidak fillable: hanya berubah lewat MarketingDraftService dan StoryboardGenerator.
// visual_mode tidak lagi diisi dari formulir (D-166): diturunkan dari video_tool oleh MarketingDraftService.
#[Fillable(['type', 'platform', 'title', 'body', 'sources', 'source_period', 'scheduled_on', 'duration_seconds', 'music_note', 'video_tool', 'video_style', 'voice', 'narration', 'with_mascot'])]
class MarketingDraft extends Model
{
    use HasPublicId;
    use HasVideoProduction;
    use SoftDeletes;

    public const DRAFT = 'draft';

    public const IN_REVIEW = 'in_review';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const POSTED = 'posted';

    public const MANUAL = 'manual';

    public const AI = 'ai';

    public const HERMES = 'hermes';

    /** Semua jenis yang pernah ada (label untuk data lama). */
    public const TYPES = ['video_script' => 'Skrip video', 'caption' => 'Caption', 'calendar_item' => 'Kalender konten', 'trend_report' => 'Riset tren'];

    /**
     * Jenis yang boleh dibuat sekarang. Skrip video dan kalender konten digabung menjadi satu (rencana video, bertanggal);
     * caption pindah ke Generator Caption (tabel caption_generations), bukan draf yang diajukan.
     */
    public const CREATABLE_TYPES = ['video_script', 'trend_report'];

    public const PLATFORMS = ['instagram' => 'Instagram', 'tiktok' => 'TikTok'];

    /** Draf hanya boleh disunting saat belum diajukan atau setelah ditolak. */
    public const EDITABLE = [self::DRAFT, self::REJECTED];

    /** Status storyboard otomatis untuk draf skrip video. */
    public const STORYBOARD_PENDING = 'pending';

    public const STORYBOARD_READY = 'ready';

    public const STORYBOARD_FAILED = 'failed';

    /** Mode AI penuh menunggu foto acuan cukup; AI belum dipanggil. */
    public const STORYBOARD_WAITING = 'waiting';

    /** Sumber visual video: foto/rekaman tim (bawaan) atau dibuat AI sepenuhnya dari foto acuan produk asli. */
    public const VISUAL_MODES = ['team' => 'Foto/rekaman tim', 'ai' => 'Dibuat AI sepenuhnya'];

    /** Mode AI penuh wajib minimal 2 foto acuan supaya tampilan produk mengikuti produk asli. */
    public const MIN_AI_REFERENCES = 2;

    /** Pilihan durasi video (detik); kosong berarti 30 detik. */
    public const DURATIONS = [15, 30, 60];

    /** Batas foto acuan (D-163): ikut jumlah adegan storyboard, paling sedikit BASE_REFERENCES, paling banyak MAX_REFERENCES. */
    public const BASE_REFERENCES = 6;

    public const MAX_REFERENCES = 12;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['scheduled_on' => 'date', 'submitted_at' => 'datetime', 'reviewed_at' => 'datetime', 'posted_at' => 'datetime', 'storyboard' => 'array', 'storyboard_at' => 'datetime', 'with_mascot' => 'boolean', 'narration' => 'boolean', 'assets_purge_notified_at' => 'datetime', 'final_uploaded_at' => 'datetime', 'final_deleted_at' => 'datetime', 'video_approved_at' => 'datetime'];
    }

    /** Alat produksi video (D-166) dari config/marketing.php: label, petunjuk, dan daftar gaya. @return array<string, array{label: string, hint: string, styles: array<string, string>}> */
    public static function videoTools(): array
    {
        return config('marketing.video_tools');
    }

    /** Veo membuat seluruh video dengan AI; alat lain memakai bahan nyata atau animasi kode. */
    public static function visualModeFor(string $tool): string
    {
        return $tool === 'veo' ? 'ai' : 'team';
    }

    public static function videoJobKey(): string
    {
        return 'marketing_draft_id';
    }

    public function videoAuditPrefix(): string
    {
        return 'marketing_draft';
    }

    public function videoStoragePrefix(): string
    {
        return "marketing-videos/{$this->id}";
    }

    public function videoApiBase(): string
    {
        return "/api/v1/admin/marketing-drafts/{$this->public_id}/video";
    }

    public function videoFileName(): string
    {
        return "draf-{$this->number}";
    }

    public function videoNotifyRoles(): array
    {
        return ['marketing'];
    }

    /** Batas Bahan tambahan, satu per adegan: 6 sebelum storyboard ada, lalu sebanyak adegannya (StoryboardGenerator memotong di 12). */
    public function maxReferences(): int
    {
        $scenes = is_array($this->storyboard['scenes'] ?? null) ? count($this->storyboard['scenes']) : 0;

        return max(self::BASE_REFERENCES, min(self::MAX_REFERENCES, $scenes));
    }

    /**
     * Lampiran acuan revisi video (D-182), tabel yang sama dengan bahan Studio Video.
     *
     * @return HasMany<StudioVideoAsset, $this>
     */
    public function assets(): HasMany
    {
        return $this->hasMany(StudioVideoAsset::class)->orderBy('id');
    }

    /** @return HasMany<MarketingDraftReference, $this> */
    public function references(): HasMany
    {
        return $this->hasMany(MarketingDraftReference::class)->orderBy('id');
    }

    /**
     * Video Studio yang dibuat dari draf ini (D-210, satu per draf).
     *
     * @return HasOne<StudioVideo, $this>
     */
    public function studioVideo(): HasOne
    {
        return $this->hasOne(StudioVideo::class);
    }

    /**
     * Bahan tambahan (tanpa adegan) dulu sesuai urutan unggah, lalu bahan per adegan. Nomor urut Bahan tambahan sama dengan
     * "foto N" di storyboard; pekerja dan editor memakai urutan ini.
     *
     * @return Collection<int, MarketingDraftReference>
     */
    public function orderedReferences(): Collection
    {
        return $this->references->sortBy(fn (MarketingDraftReference $reference) => [$reference->scene !== null, $reference->scene ?? 0, $reference->id])->values();
    }

    /** Jumlah bahan yang disarankan storyboard untuk adegan (1 atau 2); null bila adegan tidak ada. */
    public function sceneAssetLimit(int $scene): ?int
    {
        $scenes = $this->storyboard_status === self::STORYBOARD_READY ? ($this->storyboard['scenes'] ?? []) : [];
        if (! is_array($scenes) || ! isset($scenes[$scene - 1])) {
            return null;
        }

        return max(1, min(MarketingDraftReference::MAX_PER_SCENE, (int) ($scenes[$scene - 1]['assets'] ?? 1)));
    }

    /** @return HasMany<MarketingDraftNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(MarketingDraftNote::class)->orderBy('id');
    }

    /** @return HasMany<MarketingDraftMetric, $this> */
    public function metrics(): HasMany
    {
        return $this->hasMany(MarketingDraftMetric::class);
    }

    /** Draf ditempel manual ke Instagram/TikTok yang tidak membaca Markdown, jadi tandanya dibuang saat disimpan. */
    public static function plain(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = preg_replace(['/\[([^\]\n]+)\]\((https?:\/\/[^)\s]+)\)/', '/\*\*|__/', '/^#{1,6}\s+/m', '/^(\s*)\*\s+/m'], ['$1 ($2)', '', '', '$1- '], $text);

        return $text;
    }

    /** @return Attribute<string, string|null> */
    protected function title(): Attribute
    {
        return Attribute::set(fn (?string $value) => self::plain($value));
    }

    /** @return Attribute<string, string|null> */
    protected function body(): Attribute
    {
        return Attribute::set(fn (?string $value) => self::plain($value));
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
