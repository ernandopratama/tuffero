<?php

namespace App\Services;

use App\Jobs\GenerateVideoCaption;
use App\Models\AuditLog;
use App\Models\MarketingDraft;
use App\Models\MarketingVideoJob;
use App\Models\StudioVideo;
use App\Models\StudioVideoAsset;
use App\Models\StudioVideoLinkComment;
use App\Models\User;
use App\Notifications\StaffEvent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Produksi video dari draf yang sudah disetujui (D-166) atau dari Studio Video Pemilik/Super Admin (D-167). Alur per versi:
 * queued → running (pekerja di laptop editor mengambilnya) → review (preview siap) atau needs_input (pekerja bertanya) atau failed.
 * Rekaman staf (D-211) lewat tahap storyboard dulu: running → storyboard (pekerja berhenti) → pembuat menyetujui → versi render
 * diantre dengan salinan storyboard itu. Revisi storyboard = versi baru yang menyusun storyboard lagi.
 * Marketing meninjau: minta revisi lewat prompt (versi baru `revise`) atau menyetujui hasil (versi `final` diantre). Final yang
 * diunggah disimpan di draf, lalu caption dibuat lewat Generator Caption. Publikasi tetap manual (BR-19): tidak ada posting otomatis.
 * Subjek (draf atau studio) memakai kolom hasil yang sama (HasVideoProduction). Semua perpindahan mengunci baris subjek supaya dua klik bersamaan atau pekerja dan Marketing tidak saling menimpa.
 */
class VideoProductionService
{
    public function __construct(private StaffNotifier $notifier, private ImageService $images) {}

    /** Saldo ElevenLabs terakhir yang dilaporkan pekerja laptop (server tidak memegang API key ElevenLabs). */
    public const ELEVENLABS_KEY = 'video-worker:elevenlabs';

    /** @param  array{character_limit: int, character_count: int, next_reset_unix?: int|null}  $data */
    public function recordElevenLabs(array $data): void
    {
        Cache::put(self::ELEVENLABS_KEY, [
            'limit' => (int) $data['character_limit'],
            'used' => (int) $data['character_count'],
            'reset_at' => isset($data['next_reset_unix']) ? now()->setTimestamp((int) $data['next_reset_unix'])->toIso8601String() : null,
            'reported_at' => now()->toIso8601String(),
        ], now()->addDays(30));
    }

    /**
     * Saldo untuk formulir suara: null bila pekerja belum pernah melapor. `low` = sisa di bawah satu part narasi
     * (marketing.elevenlabs_low_credits), sehingga suara ElevenLabs dikunci di formulir.
     *
     * @return array{limit: int, used: int, remaining: int, reset_at: ?string, reported_at: string, low: bool}|null
     */
    public function elevenLabs(): ?array
    {
        $saved = Cache::get(self::ELEVENLABS_KEY);
        if (! is_array($saved)) {
            return null;
        }
        $remaining = max(0, $saved['limit'] - $saved['used']);

        return [...$saved, 'remaining' => $remaining, 'low' => $remaining < (int) config('marketing.elevenlabs_low_credits')];
    }

    // ---------------------------------------------------------------- dashboard (Marketing)

    /** Versi pertama: hanya draf skrip video yang sudah disetujui, storyboard-nya siap, dan belum punya pekerjaan aktif. */
    public function start(MarketingDraft|StudioVideo $draft, User $actor): MarketingDraft|StudioVideo
    {
        return DB::transaction(function () use ($draft, $actor) {
            $draft = $this->lockDraft($draft);
            if ($draft instanceof MarketingDraft && $draft->storyboard_status !== MarketingDraft::STORYBOARD_READY) {
                throw ValidationException::withMessages(['video' => 'Storyboard belum siap. Tunggu sampai storyboard selesai disusun.']);
            }
            if (! in_array($draft->videoState(), ['idle', 'failed'], true)) {
                throw ValidationException::withMessages(['video' => 'Video ini sudah dibuat. Gunakan revisi lewat prompt.']);
            }
            // D-210: Rekaman staf menyusun klip dan foto tim, jadi minimal satu bahan foto atau video.
            if ($draft instanceof StudioVideo && $draft->video_tool === self::STAFF_TOOL && ! $draft->assets()->whereIn('kind', ['image', 'video'])->exists()) {
                throw ValidationException::withMessages(['video' => 'Rekaman staf butuh minimal satu foto atau klip video di Bahan.']);
            }
            $job = $this->queue($draft, MarketingVideoJob::GENERATE, null, $actor);
            AuditLog::record($draft->videoAuditPrefix().'.video_started', $draft, ['version' => $job->version, 'tool' => $draft->video_tool, 'style' => $draft->video_style], $actor->id);

            return $draft->refresh();
        });
    }

    /**
     * Revisi lewat prompt: versi baru dari preview terakhir, atau jawaban untuk pertanyaan pekerja. Prompt disimpan apa adanya
     * dan dikirim ke pekerja sebagai data di dalam templat tetap, bukan sebagai perintah bebas.
     */
    public function revise(MarketingDraft|StudioVideo $draft, string $prompt, User $actor): MarketingDraft|StudioVideo
    {
        return DB::transaction(function () use ($draft, $prompt, $actor) {
            $draft = $this->lockDraft($draft);
            $state = $draft->videoState();
            if (! in_array($state, ['review', 'storyboard', 'needs_input', 'failed'], true)) {
                throw ValidationException::withMessages(['prompt' => 'Revisi bisa dikirim setelah storyboard atau preview siap, saat pekerja bertanya, atau setelah gagal.']);
            }
            $last = $this->latest($draft);
            // Pertanyaan saat render final dijawab di versi final berikutnya; selain itu versi revisi baru.
            $kind = $last->kind === MarketingVideoJob::FINAL ? MarketingVideoJob::FINAL : MarketingVideoJob::REVISE;
            if (in_array($last->status, [MarketingVideoJob::REVIEW, MarketingVideoJob::STORYBOARD, MarketingVideoJob::NEEDS_INPUT], true)) {
                $last->forceFill(['status' => MarketingVideoJob::DONE, 'finished_at' => $last->finished_at ?? now()])->save();
            }
            // Revisi dari versi lama yang dipilih (D-170); null = pekerja memakai versi terakhir seperti biasa.
            $job = $this->queue($draft, $kind, $prompt, $actor, $kind === MarketingVideoJob::FINAL ? $last->base_version : $draft->video_base_version);
            AuditLog::record($draft->videoAuditPrefix().'.video_revised', $draft, ['version' => $job->version, 'kind' => $kind, 'base_version' => $job->base_version, 'prompt' => Str::limit($prompt, 300)], $actor->id);

            return $draft->refresh();
        });
    }

    /** Marketing menyetujui preview terakhir: render final penuh diantre, caption dibuat setelah final diunggah. */
    public function approve(MarketingDraft|StudioVideo $draft, User $actor): MarketingDraft|StudioVideo
    {
        return DB::transaction(function () use ($draft, $actor) {
            $draft = $this->lockDraft($draft);
            if ($draft->videoState() !== 'review') {
                throw ValidationException::withMessages(['video' => 'Tidak ada preview yang menunggu persetujuan. Muat ulang halaman.']);
            }
            $last = $this->latest($draft);
            $last->forceFill(['status' => MarketingVideoJob::DONE])->save();
            // Yang disetujui: versi lama yang sedang dipilih (D-170), atau preview terakhir.
            $approved = $draft->video_base_version ?? $last->version;
            $draft->forceFill(['video_approved_by_user_id' => $actor->id, 'video_approved_at' => now()])->save();
            $job = $this->queue($draft, MarketingVideoJob::FINAL, null, $actor, $approved);
            AuditLog::record($draft->videoAuditPrefix().'.video_approved', $draft, ['approved_version' => $approved, 'final_version' => $job->version], $actor->id);

            return $draft->refresh();
        });
    }

    /**
     * D-211: pembuat video menyetujui storyboard terakhir. Versi render diantre dengan salinan storyboard itu, jadi pekerja
     * merender persis yang disetujui. Pengecekan "hanya pembuat" ada di controller.
     */
    public function approveStoryboard(StudioVideo $studio, User $actor): StudioVideo
    {
        return DB::transaction(function () use ($studio, $actor) {
            $studio = $this->lockDraft($studio);
            if ($studio->videoState() !== 'storyboard') {
                throw ValidationException::withMessages(['video' => 'Tidak ada storyboard yang menunggu persetujuan. Muat ulang halaman.']);
            }
            $last = $this->latest($studio);
            $last->forceFill(['status' => MarketingVideoJob::DONE])->save();
            $job = $this->queue($studio, $last->kind, null, $actor);
            $job->forceFill(['storyboard' => $last->storyboard, 'storyboard_approved_at' => now(), 'storyboard_approved_by_user_id' => $actor->id, 'message' => 'Storyboard disetujui. Menunggu laptop editor merender.'])->save();
            AuditLog::record('studio_video.storyboard_approved', $studio, ['storyboard_version' => $last->version, 'render_version' => $job->version], $actor->id);

            return $studio->refresh();
        });
    }

    /**
     * Audio storyboard yang menunggu persetujuan (18 Des 2026): titik mulai lagu dan suasana serta dinamika musik per adegan,
     * diubah tim sebelum pembuat menyetujui. Kosong = hapus nilainya. Persetujuan menyalin storyboard ini ke versi render.
     *
     * @param  array{musik_mulai?: int|float|string|null, adegan: list<array{suasana?: string|null, musik?: string|null}>}  $audio
     */
    public function storyboardAudio(StudioVideo $studio, array $audio, User $actor): StudioVideo
    {
        return DB::transaction(function () use ($studio, $audio, $actor) {
            $studio = $this->lockDraft($studio);
            $job = $studio->videoState() === 'storyboard' ? $this->latest($studio) : null;
            if (! $job || count($job->storyboard['adegan'] ?? []) !== count($audio['adegan'])) {
                throw ValidationException::withMessages(['video' => 'Storyboard sudah berubah. Muat ulang halaman.']);
            }
            $storyboard = $job->storyboard;
            $storyboard['musik_mulai'] = isset($audio['musik_mulai']) ? +$audio['musik_mulai'] : null;
            foreach ($storyboard['adegan'] as $i => $scene) {
                $storyboard['adegan'][$i]['suasana'] = $audio['adegan'][$i]['suasana'] ?? null;
                $storyboard['adegan'][$i]['musik'] = $audio['adegan'][$i]['musik'] ?? null;
            }
            $job->forceFill(['storyboard' => $storyboard])->save();
            AuditLog::record('studio_video.storyboard_audio', $studio, ['storyboard_version' => $job->version], $actor->id);

            return $studio->refresh();
        });
    }

    /** Membatalkan pekerjaan yang masih antre, berjalan, atau menunggu jawaban. Preview lama tetap tersimpan. */
    public function cancel(MarketingDraft|StudioVideo $draft, MarketingVideoJob $job, User $actor): MarketingDraft|StudioVideo
    {
        return DB::transaction(function () use ($draft, $job, $actor) {
            $draft = $this->lockDraft($draft);
            $job = MarketingVideoJob::lockForUpdate()->whereKey($job->id)->where($draft::videoJobKey(), $draft->id)->firstOrFail();
            if (! in_array($job->status, MarketingVideoJob::ACTIVE, true)) {
                throw ValidationException::withMessages(['video' => 'Pekerjaan ini sudah selesai. Muat ulang halaman.']);
            }
            $job->forceFill(['status' => MarketingVideoJob::CANCELLED, 'finished_at' => now()])->save();
            // D-211: render dari storyboard yang disetujui dibatalkan: storyboard itu kembali menunggu persetujuan.
            $storyboardJob = $job->storyboard_approved_at ? $draft->videoJobs()->where('version', '<', $job->version)->where('status', '!=', MarketingVideoJob::CANCELLED)->reorder('version', 'desc')->first() : null;
            if ($storyboardJob && $storyboardJob->status === MarketingVideoJob::DONE && $storyboardJob->storyboard && ! $storyboardJob->preview_path) {
                $storyboardJob->forceFill(['status' => MarketingVideoJob::STORYBOARD])->save();
            }
            // Revisi atau render final dibatalkan: preview versi sebelumnya kembali menunggu tinjauan (revisi lain atau setujui),
            // dan persetujuan yang memicu render final dibatalkan bersamanya.
            if ($job->kind !== MarketingVideoJob::GENERATE && ! $storyboardJob) {
                $previous = $draft->videoJobs()->where('version', '<', $job->version)->where('status', '!=', MarketingVideoJob::CANCELLED)->reorder('version', 'desc')->first();
                if ($previous && $previous->status === MarketingVideoJob::DONE && $previous->preview_path) {
                    $previous->forceFill(['status' => MarketingVideoJob::REVIEW])->save();
                    // Pilihan versi lama (D-170) dipulihkan bersama tinjauannya.
                    $draft->forceFill(['video_base_version' => $job->base_version !== $previous->version ? $job->base_version : null])->save();
                }
                if ($job->kind === MarketingVideoJob::FINAL) {
                    $draft->forceFill(['video_approved_by_user_id' => null, 'video_approved_at' => null])->save();
                }
            }
            AuditLog::record($draft->videoAuditPrefix().'.video_cancelled', $draft, ['version' => $job->version], $actor->id);

            return $draft->refresh();
        });
    }

    /**
     * Rollback (D-170): memilih preview versi lama sebagai dasar revisi berikutnya atau final, atau kembali ke versi terakhir
     * (`$version` null atau sama dengan versi terakhir). Hanya saat preview menunggu tinjauan dan preview versi itu masih tersimpan.
     */
    public function selectBase(MarketingDraft|StudioVideo $draft, ?int $version, User $actor): MarketingDraft|StudioVideo
    {
        return DB::transaction(function () use ($draft, $version, $actor) {
            $draft = $this->lockDraft($draft);
            if ($draft->videoState() !== 'review') {
                throw ValidationException::withMessages(['version' => 'Versi bisa dipilih saat preview menunggu tinjauan. Muat ulang halaman.']);
            }
            $latest = $this->latest($draft);
            if ($version === null || $version === $latest->version) {
                $version = null;
            } elseif (! $draft->videoJobs()->where('version', '<', $latest->version)->where('version', $version)
                ->where('kind', '!=', MarketingVideoJob::FINAL)->where('status', MarketingVideoJob::DONE)->whereNotNull('preview_path')->exists()) {
                throw ValidationException::withMessages(['version' => 'Preview versi itu sudah tidak tersimpan.']);
            }
            $draft->forceFill(['video_base_version' => $version])->save();
            AuditLog::record($draft->videoAuditPrefix().'.video_base_selected', $draft, ['version' => $version ?? $latest->version, 'latest_version' => $latest->version], $actor->id);

            return $draft->refresh();
        });
    }

    /** Membuat ulang caption bila pembuatan otomatis gagal (AI mati atau kuota habis). */
    public function regenerateCaption(MarketingDraft|StudioVideo $draft, User $actor): MarketingDraft|StudioVideo
    {
        if (! $draft->final_video_path) {
            throw ValidationException::withMessages(['caption' => 'Caption dibuat setelah video final siap.']);
        }
        GenerateVideoCaption::dispatchSync($draft->id, $actor->id, $draft instanceof StudioVideo);

        return $draft->refresh();
    }

    /**
     * Menghapus Studio Video (D-167) beserta semua versi, preview, final, cover, dan caption studionya. Ditolak selama laptop
     * editor sedang mengerjakannya (antre, berjalan, atau render final): batalkan dulu. File dihapus setelah transaksi selesai.
     */
    public function destroyStudio(StudioVideo $studio, User $actor): void
    {
        $folder = DB::transaction(function () use ($studio, $actor) {
            $studio = StudioVideo::lockForUpdate()->findOrFail($studio->id);
            $studio->load('videoJobs');
            if (in_array($studio->videoState(), ['queued', 'working', 'finalizing'], true)) {
                throw ValidationException::withMessages(['video' => 'Video sedang dibuat laptop editor. Batalkan dulu, lalu hapus.']);
            }
            AuditLog::record('studio_video.deleted', $studio, ['title' => $studio->title, 'versions' => $studio->videoJobs->count(), 'had_final' => (bool) $studio->final_video_path], $actor->id);
            $caption = $studio->captionGeneration()->where('studio', true)->first();
            $studio->delete(); // versi produksi ikut terhapus (FK cascade)
            $caption?->delete();

            return $studio->videoStoragePrefix();
        });

        Storage::disk('local')->deleteDirectory($folder);
    }

    /**
     * Jenis bahan Studio Video (D-168) per MIME hasil deteksi isi berkas: [jenis, ekstensi simpan, batas KB]. Foto disimpan ulang
     * sebagai WebP (metadata dan isi tersembunyi terbuang); video, PDF, dan teks disimpan apa adanya di disk privat.
     */
    public const STUDIO_ASSET_TYPES = [
        'image/jpeg' => ['image', 'webp', 10240],
        'image/png' => ['image', 'webp', 10240],
        // Video bahan 50 MB (D-170): unggahan besar menahan proses PHP lama dan memberatkan server.
        'video/mp4' => ['video', 'mp4', 51200],
        'video/quicktime' => ['video', 'mov', 51200],
        'video/webm' => ['video', 'webm', 51200],
        'application/pdf' => ['document', 'pdf', 20480],
        'text/plain' => ['text', 'txt', 1024],
        // D-210: suara VO rekaman tim, satu per video, hanya untuk alat Rekaman staf. Pekerja menyelaraskan subtitle dengan suaranya.
        'audio/mpeg' => ['audio', 'mp3', 20480],
        'audio/wav' => ['audio', 'wav', 20480],
        'audio/x-wav' => ['audio', 'wav', 20480],
        'audio/mp4' => ['audio', 'm4a', 20480],
        'audio/x-m4a' => ['audio', 'm4a', 20480],
    ];

    /** Alat Studio Video yang menyusun bahan rekaman tim (D-210). */
    public const STAFF_TOOL = 'staff';

    /** Bahan Studio Video atau lampiran acuan revisi video draf (D-182); aturan berkas dan batas jumlahnya sama. */
    public function addStudioAsset(MarketingDraft|StudioVideo $studio, UploadedFile $file, User $actor): MarketingDraft|StudioVideo
    {
        [$kind, $ext, $maxKb] = self::STUDIO_ASSET_TYPES[$file->getMimeType()] ?? throw ValidationException::withMessages(['file' => 'Jenis berkas tidak didukung.']);
        if ($file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => 'Berkas ini maksimal '.intdiv($maxKb, 1024).' MB.']);
        }

        return DB::transaction(function () use ($studio, $file, $actor, $kind, $ext) {
            $studio = $this->lockStudioAssets($studio);
            if ($studio->assets()->count() >= StudioVideoAsset::MAX_PER_VIDEO) {
                throw ValidationException::withMessages(['file' => 'Maksimal '.StudioVideoAsset::MAX_PER_VIDEO.' bahan per video. Hapus yang tidak dipakai dulu.']);
            }
            if ($kind === 'audio' && (! $studio instanceof StudioVideo || $studio->video_tool !== self::STAFF_TOOL)) {
                throw ValidationException::withMessages(['file' => 'Suara VO hanya untuk alat Rekaman staf.']);
            }
            if ($kind === 'audio' && $studio->assets()->where('kind', 'audio')->exists()) {
                throw ValidationException::withMessages(['file' => 'Satu video hanya satu suara VO. Hapus yang lama dulu.']);
            }

            $path = $studio->videoStoragePrefix().'/bahan/'.Str::random(32).'.'.$ext;
            $kind === 'image'
                ? Storage::disk('local')->put($path, $this->images->toWebp($file, 2048, 90))
                : Storage::disk('local')->putFileAs(dirname($path), $file, basename($path));
            // Nama asli hanya untuk tampilan: tanpa folder dan karakter kendali.
            $name = Str::limit(trim(preg_replace('#[\x00-\x1F\x7F/\\\\]#u', '', $file->getClientOriginalName())) ?: 'bahan', 150, '');
            $asset = $studio->assets()->create([
                'kind' => $kind, 'original_name' => $name, 'path' => $path,
                'mime' => $kind === 'image' ? 'image/webp' : $file->getMimeType(),
                'size_bytes' => Storage::disk('local')->size($path), 'uploaded_by_user_id' => $actor->id,
            ]);
            AuditLog::record($studio->videoAuditPrefix().'.asset_added', $studio, ['asset' => $asset->public_id, 'kind' => $kind], $actor->id);

            return $studio->refresh();
        });
    }

    public function deleteStudioAsset(MarketingDraft|StudioVideo $studio, StudioVideoAsset $asset, User $actor): MarketingDraft|StudioVideo
    {
        return DB::transaction(function () use ($studio, $asset, $actor) {
            $studio = $this->lockStudioAssets($studio);
            abort_unless((int) $asset->{$studio instanceof StudioVideo ? 'studio_video_id' : 'marketing_draft_id'} === (int) $studio->id, 404);
            Storage::disk('local')->delete($asset->path);
            $asset->delete();
            AuditLog::record($studio->videoAuditPrefix().'.asset_deleted', $studio, ['asset' => $asset->public_id, 'kind' => $asset->kind], $actor->id);

            return $studio->refresh();
        });
    }

    /**
     * "Jadikan revisi" dari komentar link preview: gambar komentar (sudah WebP) disalin ke Bahan supaya pekerja ikut mengunduhnya,
     * lalu komentar ditandai terpakai. Teks revisinya dikirim tim lewat kotak revisi seperti biasa. Mengembalikan nama bahan baru.
     */
    public function useLinkComment(StudioVideo $studio, StudioVideoLinkComment $comment, User $actor): ?string
    {
        return DB::transaction(function () use ($studio, $comment, $actor) {
            $studio = $this->lockStudioAssets($studio);
            abort_unless((int) $comment->studio_video_id === (int) $studio->id, 404);
            $name = null;
            $disk = Storage::disk('local');
            if ($comment->attachment_path && $disk->exists($comment->attachment_path)) {
                if ($studio->assets()->count() >= StudioVideoAsset::MAX_PER_VIDEO) {
                    throw ValidationException::withMessages(['file' => 'Bahan penuh (maks '.StudioVideoAsset::MAX_PER_VIDEO.'). Hapus bahan lama dulu supaya gambar komentar ikut terkirim.']);
                }
                $path = $studio->videoStoragePrefix().'/bahan/'.Str::random(32).'.webp';
                $disk->copy($comment->attachment_path, $path);
                $name = 'komentar-'.substr($comment->public_id, -6).'.webp';
                $studio->assets()->create([
                    'kind' => 'image', 'original_name' => $name, 'path' => $path, 'mime' => 'image/webp',
                    'size_bytes' => $disk->size($path), 'uploaded_by_user_id' => $actor->id,
                ]);
            }
            $comment->forceFill(['used_at' => now(), 'used_by_user_id' => $actor->id])->save();
            AuditLog::record('studio_video.link_comment_used', $studio, ['comment' => $comment->public_id, 'asset' => $name], $actor->id);

            return $name;
        });
    }

    /** Bahan dikunci selama laptop editor mengerjakan video, karena pekerja mengunduhnya di awal pekerjaan. */
    private function lockStudioAssets(MarketingDraft|StudioVideo $studio): MarketingDraft|StudioVideo
    {
        $studio = $studio::lockForUpdate()->findOrFail($studio->id);
        $studio->load('videoJobs');
        if (in_array($studio->videoState(), ['queued', 'working', 'finalizing'], true)) {
            throw ValidationException::withMessages(['file' => 'Video sedang dibuat laptop editor. Ubah bahan setelah selesai atau batalkan dulu.']);
        }

        return $studio;
    }

    // ---------------------------------------------------------------- pekerja (laptop editor)

    /**
     * Mengambil pekerjaan antre tertua. Pekerjaan berjalan yang tidak melapor lebih dari `job_stale_minutes` dianggap macet dan
     * ditandai gagal lebih dulu, supaya draf tidak terkunci selamanya bila laptop mati di tengah render.
     */
    public function claim(): ?MarketingVideoJob
    {
        return DB::transaction(function () {
            MarketingVideoJob::where('status', MarketingVideoJob::RUNNING)
                ->where('heartbeat_at', '<', now()->subMinutes((int) config('marketing.job_stale_minutes')))
                ->update(['status' => MarketingVideoJob::FAILED, 'error' => 'Pekerja berhenti melapor (laptop mati atau terputus).', 'finished_at' => now(), 'updated_at' => now()]);

            $job = MarketingVideoJob::where('status', MarketingVideoJob::QUEUED)
                ->where(fn ($query) => $query->whereNotNull('studio_video_id')
                    ->orWhereHas('draft', fn ($draft) => $draft->where('status', MarketingDraft::APPROVED)->where('type', 'video_script')))
                ->orderBy('id')->lockForUpdate()->first();
            if (! $job) {
                return null;
            }
            $job->forceFill(['status' => MarketingVideoJob::RUNNING, 'stage' => 'naskah', 'message' => 'Pekerja mulai membaca storyboard.', 'progress' => 1, 'claimed_at' => now(), 'heartbeat_at' => now()])->save();
            AuditLog::record('marketing_video_job.claimed', $job->subject(), ['version' => $job->version, 'kind' => $job->kind]);

            return $job;
        });
    }

    public function progress(MarketingVideoJob $job, string $stage, ?string $message, int $progress): MarketingVideoJob
    {
        return $this->onRunning($job, function (MarketingVideoJob $job) use ($stage, $message, $progress) {
            $job->forceFill(['stage' => $stage, 'message' => $message, 'progress' => max(0, min(99, $progress)), 'heartbeat_at' => now()])->save();
        });
    }

    /** Pekerja butuh keputusan atau persetujuan biaya: berhenti dan pertanyaannya tampil di dashboard. */
    public function ask(MarketingVideoJob $job, string $question): MarketingVideoJob
    {
        $job = $this->onRunning($job, function (MarketingVideoJob $job) use ($question) {
            $job->forceFill(['status' => MarketingVideoJob::NEEDS_INPUT, 'question' => $question, 'heartbeat_at' => now(), 'finished_at' => now()])->save();
        });
        $this->notify($job, 'Pekerja video butuh jawaban: ', $question);

        return $job;
    }

    public function fail(MarketingVideoJob $job, string $error): MarketingVideoJob
    {
        $job = $this->onRunning($job, function (MarketingVideoJob $job) use ($error) {
            $job->forceFill(['status' => MarketingVideoJob::FAILED, 'error' => $error, 'finished_at' => now()])->save();
        });
        $this->notify($job, 'Video gagal dibuat: ', $error);

        return $job;
    }

    /** Preview versi generate/revisi: MP4 disimpan di disk privat, status menjadi review. */
    public function preview(MarketingVideoJob $job, UploadedFile $video): MarketingVideoJob
    {
        if ($job->kind === MarketingVideoJob::FINAL) {
            throw ValidationException::withMessages(['video' => 'Pekerjaan final mengunggah lewat endpoint final.']);
        }
        if (self::storyboardPhase($job) === 'buat') {
            throw ValidationException::withMessages(['video' => 'Kirim storyboard dulu dan tunggu persetujuan pembuat video.']);
        }
        $this->assertMp4($video);
        $job = $this->onRunning($job, function (MarketingVideoJob $job) use ($video) {
            $path = $this->storeVideo($video, $job->subject()->videoStoragePrefix()."/preview-v{$job->version}");
            $job->forceFill(['status' => MarketingVideoJob::REVIEW, 'stage' => 'unggah', 'progress' => 100, 'message' => 'Preview siap ditinjau.', 'preview_path' => $path, 'preview_size' => $video->getSize(), 'heartbeat_at' => now(), 'finished_at' => now()])->save();
        });
        $this->notify($job, 'Preview video siap ditinjau: ', 'Versi '.$job->version);

        return $job;
    }

    /**
     * Alat Studio Video yang wajib lewat tahap storyboard (D-211). Veo (D-219): gambar adegan Nano Banana jadi bingkai storyboard,
     * klip Omni Flash yang mahal baru dibuat setelah pembuat menyetujui.
     */
    public const STORYBOARD_TOOLS = [self::STAFF_TOOL, 'veo'];

    /**
     * Tahap storyboard pekerjaan ini (D-211): `buat` = susun storyboard lalu berhenti, `pakai` = render dari storyboard yang
     * disetujui, null = tanpa tahap storyboard (alat lain, render final, atau revisi setelah storyboard pernah disetujui).
     */
    public static function storyboardPhase(MarketingVideoJob $job): ?string
    {
        $subject = $job->subject();
        if (! $subject instanceof StudioVideo || ! in_array($subject->video_tool, self::STORYBOARD_TOOLS, true) || $job->kind === MarketingVideoJob::FINAL) {
            return null;
        }
        if ($job->storyboard_approved_at) {
            return 'pakai';
        }
        $approvedBefore = $subject->videoJobs()->where('version', '<', $job->version)->where('status', '!=', MarketingVideoJob::CANCELLED)->whereNotNull('storyboard_approved_at')->exists();

        return $approvedBefore ? null : 'buat';
    }

    /**
     * Storyboard dari pekerja (D-211): adegan sudah divalidasi controller; bingkai ke-i milik adegan ke-i, disimpan ulang sebagai
     * WebP di disk privat. Pekerjaan berhenti di status storyboard sampai pembuat menyetujui atau merevisi.
     *
     * @param  array<string, mixed>  $storyboard
     * @param  array<int, UploadedFile>  $frames
     */
    public function storyboard(MarketingVideoJob $job, array $storyboard, array $frames): MarketingVideoJob
    {
        if (self::storyboardPhase($job) !== 'buat') {
            throw ValidationException::withMessages(['storyboard' => 'Pekerjaan ini tidak sedang menyusun storyboard.']);
        }
        $job = $this->onRunning($job, function (MarketingVideoJob $job) use ($storyboard, $frames) {
            // Audio pilihan tim di form video (18 Des 2026) jadi nilai bawaan; yang diisi pekerja tetap dipakai.
            $subject = $job->subject();
            if ($subject instanceof StudioVideo) {
                $storyboard['musik_mulai'] ??= $subject->musik_mulai;
                foreach ($storyboard['adegan'] as $i => $scene) {
                    $storyboard['adegan'][$i]['suasana'] ??= $subject->suasana;
                }
            }
            $prefix = $job->subject()->videoStoragePrefix()."/storyboard-v{$job->version}";
            foreach ($storyboard['adegan'] as $i => $scene) {
                $path = null;
                if (isset($frames[$i])) {
                    $path = $prefix.'/'.($i + 1).'-'.Str::random(16).'.webp';
                    Storage::disk('local')->put($path, $this->images->toWebp($frames[$i], 720, 82));
                }
                $storyboard['adegan'][$i]['bingkai'] = $path;
            }
            $job->forceFill(['status' => MarketingVideoJob::STORYBOARD, 'storyboard' => $storyboard, 'stage' => 'naskah', 'progress' => 100, 'message' => 'Storyboard siap ditinjau.', 'heartbeat_at' => now(), 'finished_at' => now()])->save();
        });
        $this->notify($job, 'Storyboard video siap ditinjau: ', 'Versi '.$job->version);

        return $job;
    }

    /** Video final + cover: disimpan di draf, pekerjaan selesai, lalu caption dibuat di antrean. */
    public function final(MarketingVideoJob $job, UploadedFile $video, UploadedFile $cover): MarketingVideoJob
    {
        if ($job->kind !== MarketingVideoJob::FINAL) {
            throw ValidationException::withMessages(['video' => 'Hanya pekerjaan final yang boleh mengunggah video final.']);
        }
        $this->assertMp4($video);
        $job = $this->onRunning($job, function (MarketingVideoJob $job) use ($video, $cover) {
            $subject = $job->subject();
            $draft = $subject::lockForUpdate()->findOrFail($subject->id);
            $videoPath = $this->storeVideo($video, $draft->videoStoragePrefix()."/final-v{$job->version}");
            $coverPath = $draft->videoStoragePrefix()."/cover-v{$job->version}-".Str::random(16).'.webp';
            Storage::disk('local')->put($coverPath, $this->images->toWebp($cover, 1920, 88));
            foreach ([$draft->final_video_path, $draft->final_cover_path] as $old) {
                if ($old) {
                    Storage::disk('local')->delete($old);
                }
            }
            $draft->forceFill(['final_video_path' => $videoPath, 'final_video_size' => $video->getSize(), 'final_cover_path' => $coverPath, 'final_uploaded_at' => now(), 'caption_generation_id' => null, 'caption_error' => null])->save();
            $job->forceFill(['status' => MarketingVideoJob::DONE, 'stage' => 'unggah', 'progress' => 100, 'message' => 'Video final tersimpan.', 'heartbeat_at' => now(), 'finished_at' => now()])->save();
            AuditLog::record($draft->videoAuditPrefix().'.video_final_uploaded', $draft, ['version' => $job->version, 'size' => $video->getSize()]);
            if ($draft->video_approved_by_user_id) {
                GenerateVideoCaption::dispatch($draft->id, $draft->video_approved_by_user_id, $draft instanceof StudioVideo)->afterCommit();
            }
        });
        $this->notify($job, 'Video final siap diunduh: ', 'Versi '.$job->version);

        return $job;
    }

    // ---------------------------------------------------------------- bantuan

    private function queue(MarketingDraft|StudioVideo $draft, string $kind, ?string $prompt, User $actor, ?int $base = null): MarketingVideoJob
    {
        if ($draft->videoJobs()->whereIn('status', MarketingVideoJob::ACTIVE)->exists()) {
            throw ValidationException::withMessages(['video' => 'Masih ada pekerjaan video yang berjalan untuk video ini.']);
        }
        $version = (int) $draft->videoJobs()->max('version') + 1;

        $job = new MarketingVideoJob;
        $job->setAttribute($draft::videoJobKey(), $draft->id);
        $job->forceFill([
            'version' => $version, 'base_version' => $base, 'kind' => $kind, 'prompt' => $prompt, 'status' => MarketingVideoJob::QUEUED,
            'stage' => 'antre', 'message' => 'Menunggu laptop editor mengambil pekerjaan.', 'progress' => 0, 'requested_by_user_id' => $actor->id,
        ])->save();
        // Pilihan versi lama sudah tercatat di pekerjaan ini; versi baru menjadi yang terakhir.
        $draft->forceFill(['video_base_version' => null])->save();

        return $job;
    }

    private function lockDraft(MarketingDraft|StudioVideo $draft): MarketingDraft|StudioVideo
    {
        $draft = $draft::lockForUpdate()->findOrFail($draft->id);
        if ($draft instanceof MarketingDraft && ($draft->type !== 'video_script' || $draft->status !== MarketingDraft::APPROVED)) {
            throw ValidationException::withMessages(['video' => 'Video hanya dibuat dari draf skrip video yang sudah disetujui.']);
        }
        $draft->load('videoJobs');

        return $draft;
    }

    private function latest(MarketingDraft|StudioVideo $draft): MarketingVideoJob
    {
        return $draft->videoJobs()->where('status', '!=', MarketingVideoJob::CANCELLED)->reorder('version', 'desc')->lockForUpdate()->firstOrFail();
    }

    /** @param callable(MarketingVideoJob): void $change */
    private function onRunning(MarketingVideoJob $job, callable $change): MarketingVideoJob
    {
        return DB::transaction(function () use ($job, $change) {
            $job = MarketingVideoJob::lockForUpdate()->findOrFail($job->id);
            if ($job->status !== MarketingVideoJob::RUNNING) {
                throw ValidationException::withMessages(['status' => 'Pekerjaan ini tidak sedang berjalan (dibatalkan atau sudah selesai).']);
            }
            $change($job);

            return $job->refresh();
        });
    }

    /** MP4 asli: selain mimetypes, kotak `ftyp` di byte 4–8 diperiksa supaya file lain yang diganti namanya ditolak. */
    private function assertMp4(UploadedFile $file): void
    {
        $head = (string) @file_get_contents($file->getRealPath(), false, null, 0, 12);
        if (substr($head, 4, 4) !== 'ftyp') {
            throw ValidationException::withMessages(['video' => 'File bukan video MP4.']);
        }
    }

    private function storeVideo(UploadedFile $file, string $prefix): string
    {
        $path = $prefix.'-'.Str::random(24).'.mp4';
        Storage::disk('local')->putFileAs(dirname($path), $file, basename($path));

        return $path;
    }

    private function notify(MarketingVideoJob $job, string $headline, string $body): void
    {
        $subject = $job->subject();
        $studio = $subject instanceof StudioVideo;
        $event = new StaffEvent($studio ? 'studio_video_update' : 'video_update', $studio ? 'studio' : 'draft', $subject->title, $headline.$subject->title, Str::limit($body, 300));
        $this->notifier->toRoles($subject->videoNotifyRoles(), $event);
    }
}
