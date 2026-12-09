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
 * antrean pekerja yang sama dengan draf Marketing; tidak tampil di menu Konten Marketing.
 *
 * @property CarbonInterface|null $final_uploaded_at
 * @property CarbonInterface|null $video_approved_at
 * @property CarbonInterface|null $final_deleted_at
 * @property int|null $video_base_version
 * @property string|null $voice
 * @property bool $mlt_logo
 */
// Hasil, persetujuan, dan caption tidak fillable: hanya berubah lewat VideoProductionService.
#[Fillable(['title', 'prompt', 'video_tool', 'video_style', 'voice', 'narration', 'narration_language', 'mlt_logo', 'platform'])]
class StudioVideo extends Model
{
    use HasPublicId;
    use HasVideoProduction;

    public const TUFFERO = 'tuffero';

    public const AKC = 'akc';

    /** Ruang kerja (D-188): `workspace` tidak fillable, ditentukan controller dari izin pembuat. */
    public const WORKSPACES = [self::TUFFERO => 'Tuffero', self::AKC => 'Alur Kisah Cerita'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['narration' => 'boolean', 'mlt_logo' => 'boolean', 'final_uploaded_at' => 'datetime', 'final_deleted_at' => 'datetime', 'assets_purge_notified_at' => 'datetime', 'video_approved_at' => 'datetime'];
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
        return $this->workspace === self::AKC ? ['admin-akc', 'owner', 'super-admin'] : ['owner', 'super-admin'];
    }
}
