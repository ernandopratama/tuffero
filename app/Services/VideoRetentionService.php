<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\MarketingDraft;
use App\Models\MarketingVideoJob;
use App\Models\StudioVideo;
use App\Notifications\StaffEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Masa simpan berkas video (D-170), dijalankan `videos:prune` tiap hari supaya disk server tidak menumpuk:
 * 1. Preview: hanya `marketing.preview_keep` versi terakhir yang punya preview, ditambah versi lama yang sedang dipilih (rollback).
 * 2. Final dan cover: dihapus permanen `marketing.final_keep_days` hari setelah diunggah, bersama semua preview; caption tetap.
 * 3. Bahan Studio Video dan lampiran revisi draf (D-182): pemberitahuan `asset_notice_days` hari sebelumnya, lalu dihapus `asset_keep_days` hari setelah final.
 * Setiap penghapusan tercatat di audit log (pelaku sistem). Subjek yang sedang dikerjakan laptop editor dilewati.
 */
class VideoRetentionService
{
    public function __construct(private StaffNotifier $notifier) {}

    /** @return array{previews: int, finals: int, notices: int, assets: int} */
    public function prune(): array
    {
        $count = ['previews' => 0, 'finals' => 0, 'notices' => 0, 'assets' => 0];
        foreach ([MarketingDraft::class, StudioVideo::class] as $model) {
            $finalCutoff = now()->subDays((int) config('marketing.final_keep_days'));
            $model::whereNotNull('final_video_path')->where('final_uploaded_at', '<', $finalCutoff)->pluck('id')
                ->each(function (int $id) use ($model, &$count) {
                    $count['finals'] += $this->expireFinal($model, $id);
                });
            $model::whereNull('final_deleted_at')->whereHas('videoJobs', fn ($jobs) => $jobs->whereNotNull('preview_path'), '>', (int) config('marketing.preview_keep'))->pluck('id')
                ->each(function (int $id) use ($model, &$count) {
                    $count['previews'] += $this->prunePreviews($model, $id);
                });
        }

        // Bahan Studio Video dan lampiran revisi draf (D-182) memakai aturan yang sama.
        $keep = (int) config('marketing.asset_keep_days');
        $notice = (int) config('marketing.asset_notice_days');
        foreach ([MarketingDraft::class => MarketingDraft::query(), StudioVideo::class => StudioVideo::query()] as $model => $query) {
            $studio = $model === StudioVideo::class;
            $query->whereNotNull('final_uploaded_at')->whereNull('assets_purge_notified_at')->has('assets')
                ->where('final_uploaded_at', '<', now()->subDays($keep - $notice))->get()
                ->each(function (MarketingDraft|StudioVideo $subject) use ($studio, $notice, &$count) {
                    $subject->forceFill(['assets_purge_notified_at' => now()])->save();
                    $this->notifier->toRoles($subject->videoNotifyRoles(), new StaffEvent($studio ? 'studio_video_update' : 'video_update', $studio ? 'studio' : 'draft', $subject->title,
                        ($studio ? 'Bahan akan dihapus: ' : 'Lampiran revisi akan dihapus: ').$subject->title, "Berkas video ini dihapus otomatis {$notice} hari lagi. Unduh dulu bila masih perlu."));
                    $count['notices']++;
                });
            // Bahan baru dihapus setelah pemberitahuan berumur `asset_notice_days`, jadi jadwal yang terlewat tidak memangkas masa tunggu.
            $model::whereNotNull('final_uploaded_at')->has('assets')->where('final_uploaded_at', '<', now()->subDays($keep))
                ->where('assets_purge_notified_at', '<=', now()->subDays($notice))->pluck('id')
                ->each(function (int $id) use ($model, &$count) {
                    $count['assets'] += $this->purgeAssets($model, $id);
                });
        }

        return $count;
    }

    /** @param class-string<MarketingDraft|StudioVideo> $model */
    private function expireFinal(string $model, int $id): int
    {
        $paths = DB::transaction(function () use ($model, $id) {
            $subject = $model::lockForUpdate()->with('videoJobs')->find($id);
            if (! $subject?->final_video_path || $this->busy($subject)) {
                return null;
            }
            $jobs = $subject->videoJobs->whereNotNull('preview_path');
            $paths = [$subject->final_video_path, $subject->final_cover_path, ...$jobs->pluck('preview_path')];
            AuditLog::record($subject->videoAuditPrefix().'.video_final_expired', $subject, [
                'uploaded_at' => $subject->final_uploaded_at?->toIso8601String(), 'size' => $subject->final_video_size,
                'previews' => $jobs->pluck('version')->values()->all(), 'keep_days' => (int) config('marketing.final_keep_days'),
            ]);
            MarketingVideoJob::whereIn('id', $jobs->pluck('id'))->update(['preview_path' => null, 'updated_at' => now()]);
            $subject->forceFill(['final_video_path' => null, 'final_cover_path' => null, 'final_deleted_at' => now(), 'video_base_version' => null])->save();

            return $paths;
        });
        // File dihapus setelah transaksi selesai, seperti hapus Studio: bila gagal di tengah, data tidak menunjuk file yang hilang.
        if (! $paths) {
            return 0;
        }
        Storage::disk('local')->delete(array_filter($paths));

        return 1;
    }

    /** @param class-string<MarketingDraft|StudioVideo> $model */
    private function prunePreviews(string $model, int $id): int
    {
        $paths = DB::transaction(function () use ($model, $id) {
            $subject = $model::lockForUpdate()->with('videoJobs')->find($id);
            if (! $subject || $subject->final_deleted_at) {
                return [];
            }
            $old = $subject->videoJobs->whereNotNull('preview_path')->sortByDesc('version')
                ->slice((int) config('marketing.preview_keep'))
                ->reject(fn (MarketingVideoJob $job) => $job->version === $subject->video_base_version);
            if ($old->isEmpty()) {
                return [];
            }
            AuditLog::record($subject->videoAuditPrefix().'.video_previews_pruned', $subject, ['versions' => $old->pluck('version')->sort()->values()->all(), 'keep' => (int) config('marketing.preview_keep')]);
            MarketingVideoJob::whereIn('id', $old->pluck('id'))->update(['preview_path' => null, 'updated_at' => now()]);

            return $old->pluck('preview_path')->all();
        });
        Storage::disk('local')->delete($paths);

        return count($paths);
    }

    /** @param class-string<MarketingDraft|StudioVideo> $model */
    private function purgeAssets(string $model, int $id): int
    {
        $paths = DB::transaction(function () use ($model, $id) {
            $studio = $model::lockForUpdate()->with(['videoJobs', 'assets'])->find($id);
            if (! $studio || $studio->assets->isEmpty() || $this->busy($studio)) {
                return [];
            }
            AuditLog::record($studio->videoAuditPrefix().'.assets_expired', $studio, [
                'assets' => $studio->assets->map(fn ($asset) => ['id' => $asset->public_id, 'kind' => $asset->kind, 'size' => $asset->size_bytes])->values()->all(),
                'keep_days' => (int) config('marketing.asset_keep_days'),
            ]);
            $studio->assets()->delete();

            return $studio->assets->pluck('path')->all();
        });
        Storage::disk('local')->delete($paths);

        return count($paths);
    }

    /** Laptop editor sedang mengerjakan subjek ini (antre, berjalan, atau menunggu jawaban). */
    private function busy(MarketingDraft|StudioVideo $subject): bool
    {
        return $subject->videoJobs->contains(fn (MarketingVideoJob $job) => in_array($job->status, MarketingVideoJob::ACTIVE, true));
    }
}
