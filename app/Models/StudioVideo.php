<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasVideoProduction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Studio Video (D-167): video bebas Pemilik dan Super Admin, tidak harus tentang Tuffero. Produksi lewat VideoProductionService dan
 * antrean pekerja yang sama dengan draf Marketing. D-210: juga satu-satunya tempat produksi video tim Marketing; video dengan `brand`
 * (Tuffero/King Abdi) terlihat oleh tim Marketing dan penyetuju, dan render final hanya setelah disetujui (`studio.approve`).
 *
 * @property CarbonInterface|null $final_uploaded_at
 * @property CarbonInterface|null $video_approved_at
 * @property CarbonInterface|null $final_deleted_at
 * @property int|null $video_base_version
 * @property string|null $voice
 * @property bool $mlt_logo
 * @property string|null $brand
 * @property string $aspect_ratio
 * @property string|null $narration_text
 * @property int|null $marketing_draft_id
 */
// Hasil, persetujuan, dan caption tidak fillable: hanya berubah lewat VideoProductionService.
#[Fillable(['title', 'prompt', 'video_tool', 'video_style', 'voice', 'narration', 'narration_language', 'narration_text', 'mlt_logo', 'platform', 'brand', 'aspect_ratio', 'musik_mulai', 'suasana'])]
class StudioVideo extends Model
{
    use HasPublicId;
    use HasVideoProduction;

    public const TUFFERO = 'tuffero';

    public const AKC = 'akc';

    /** Ruang kerja (D-188): `workspace` tidak fillable, ditentukan controller dari izin pembuat. */
    public const WORKSPACES = [self::TUFFERO => 'Tuffero', self::AKC => 'Alur Kisah Cerita'];

    /** Brand video tim Marketing (D-210), sama dengan Generator Skrip VO. Hanya di ruang Tuffero. */
    public const BRANDS = VoScriptGeneration::BRANDS;

    /** Format video (D-210). Pekerja menyesuaikan ukuran render: 1080x1920 atau 1080x1080. */
    public const ASPECT_RATIOS = ['9:16' => '9:16 Reels/TikTok', '1:1' => '1:1 Feed'];

    public const NARRATION_TEXT_MAX = 5000;

    /** Alat yang disunting editor Remotion lewat storyboard (D-211, D-219): hanya ini yang memakai `musik_mulai` dan `suasana`. */
    public const AUDIO_TOOLS = ['staff', 'veo'];

    /** Alat yang hanya ada di ruang Tuffero: Rekaman staf tidak dipakai Studio AKC (pemilik 18 Des 2026). */
    public const TUFFERO_ONLY_TOOLS = ['staff'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['narration' => 'boolean', 'mlt_logo' => 'boolean', 'musik_mulai' => 'float', 'final_uploaded_at' => 'datetime', 'final_deleted_at' => 'datetime', 'assets_purge_notified_at' => 'datetime', 'video_approved_at' => 'datetime'];
    }

    /**
     * Alat yang bisa dipilih. Alat dengan `enabled` salah (mis. Blender sebelum dipasang) disembunyikan dan ditolak validasi.
     *
     * @return array<string, array{label: string, hint: string, styles: array<string, string>}>
     */
    public static function tools(): array
    {
        return collect(config('marketing.studio_tools'))
            ->reject(fn (array $tool) => ($tool['enabled'] ?? true) === false)
            ->map(fn (array $tool) => collect($tool)->except('enabled')->all())
            ->all();
    }

    /** @return HasMany<StudioVideoAsset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(StudioVideoAsset::class)->orderBy('id');
    }

    /**
     * Draf skrip video asal (pintu dari Draf Konten, D-210); storyboard dan bahan per adegannya ikut dikirim ke pekerja.
     *
     * @return BelongsTo<MarketingDraft, $this>
     */
    public function sourceDraft(): BelongsTo
    {
        return $this->belongsTo(MarketingDraft::class, 'marketing_draft_id');
    }

    /** Video brand buatan tim Marketing: harus disetujui `studio.approve` sebelum render final. */
    public function needsApproval(): bool
    {
        return $this->workspace === self::TUFFERO && $this->brand !== null;
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public static function videoJobKey(): string
    {
        return 'studio_video_id';
    }

    public function videoAuditPrefix(): string
    {
        return 'studio_video';
    }

    public function videoStoragePrefix(): string
    {
        return "studio-videos/{$this->id}";
    }

    public function videoApiBase(): string
    {
        return "/api/v1/admin/studio-videos/{$this->public_id}/video";
    }

    public function videoFileName(): string
    {
        return "studio-{$this->id}";
    }

    public function videoNotifyRoles(): array
    {
        // D-188: video AKC juga dikabarkan ke tim AKC; video Tuffero tidak pernah ke akun AKC.
        if ($this->workspace === self::AKC) {
            return ['admin-akc', 'owner', 'super-admin'];
        }

        // D-210: video brand juga dikabarkan ke tim Marketing dan Admin Toko (penyetuju).
        return $this->needsApproval() ? ['marketing', 'store-admin', 'owner', 'super-admin'] : ['owner', 'super-admin'];
    }
}
