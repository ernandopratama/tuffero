<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Riwayat Generator Skrip VO: brief dari tim dan skrip dari AI (pilihan hook, context, solusi, CTA). Bukan draf: tidak diajukan
 * atau disetujui, tim cukup menyalinnya.
 *
 * Sejak revisi 15 Des 2026 pembuatan berjalan di antrean (`status`), tim menulis satu kolom `prompt` (termasuk arahan format
 * penulisan dan alur narasi), dan naskah terpilih bisa direvisi (riwayat di `revisions`). Baris lama memakai brief, komentar, dan fakta.
 * `style` adalah gaya naskah yang sedang dipakai: diisi saat dibuat dan diganti bila revisi AI memakai gaya lain.
 *
 * @property array{versions: list<string>, selected: int, originals?: list<string>}|null $script Naskah utuh, indeks yang dipakai,
 *                                                                                               dan teks asli dari AI sebelum direvisi.
 */
#[Fillable(['user_id', 'brand', 'product', 'duration_seconds', 'style', 'prompt', 'status', 'error', 'started_at', 'finished_at', 'brief', 'comment', 'facts', 'script'])]
class VoScriptGeneration extends Model
{
    use HasPublicId;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** Job paling lama 280 detik; lewat 10 menit tanpa kabar berarti macet (pekerja mati atau antrean berhenti). */
    public const STALE_MINUTES = 10;

    public const MAX_PROMPT = 4000;

    /** Masih menunggu atau berjalan, tapi sudah terlalu lama: tampil sebagai gagal dan boleh dicoba lagi. */
    public static function isStale(string $status, ?\DateTimeInterface $updatedAt): bool
    {
        return in_array($status, [self::QUEUED, self::RUNNING], true) && $updatedAt !== null && $updatedAt < now()->subMinutes(self::STALE_MINUTES);
    }

    /** Teks prompt untuk baris lama yang masih memakai tiga kolom. */
    public function promptText(): string
    {
        return $this->prompt ?? implode("\n\n", array_filter([$this->brief, $this->comment ? 'Komentar pelanggan: '.$this->comment : null, $this->facts ? "Fakta:\n".$this->facts : null]));
    }

    /** Pilihan durasi video; naskah minimal 100 kata, jadi mulai dari 45 detik. */
    public const DURATIONS = [45, 60, 90];

    public const BRANDS = ['tuffero' => 'Tuffero', 'king-abdi' => 'King Abdi'];

    /** Gaya naskah (15 Des 2026). Baris lama tanpa gaya bernilai null. Aturan tiap gaya ada di VoScriptGenerator. */
    public const STYLES = ['santai' => 'Casual/santai', 'edukatif' => 'Edukatif', 'kontroversi' => 'Kontroversi', 'promosi' => 'Promosi/Hardselling', 'playful' => 'Playful'];

    /** Jenis produk di toko yang milik King Abdi; produk tayang lainnya milik Tuffero. */
    public const KING_ABDI_TYPES = ['sambal', 'terasi', 'lainnya-paket'];

    /** Nama produk tayang untuk satu brand. @return list<string> */
    public static function productNames(string $brand): array
    {
        $kingAbdi = fn ($type) => $type->whereIn('slug', self::KING_ABDI_TYPES);

        return Product::where('is_published', true)->where('team_only', false)
            ->when($brand === 'king-abdi', fn ($query) => $query->whereHas('type', $kingAbdi), fn ($query) => $query->whereDoesntHave('type', $kingAbdi))
            ->orderBy('name')->limit(60)->pluck('name')->all();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['script' => 'array', 'duration_seconds' => 'integer', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /** @return HasMany<VoScriptRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(VoScriptRevision::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
