<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\MarketingVideoJob;
use App\Models\StudioVideo;
use App\Models\StudioVideoLink;
use App\Models\StudioVideoLinkComment;
use App\Models\User;
use App\Notifications\StaffEvent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Link preview Studio Video (5 Des 2026). Link berlaku 7 hari dan bisa dicabut; pemegang link menonton video terbaru (final bila ada,
 * selain itu preview terakhir) dan memberi maksimal 5 komentar anonim per link. Komentar tidak langsung jadi revisi: tim memilih.
 */
class StudioVideoLinkService
{
    public function __construct(private ImageService $images, private StaffNotifier $notifier) {}

    public function create(StudioVideo $studio, User $actor): StudioVideoLink
    {
        return DB::transaction(function () use ($studio, $actor) {
            StudioVideo::lockForUpdate()->findOrFail($studio->id);
            $active = StudioVideoLink::where('studio_video_id', $studio->id)->whereNull('revoked_at')->where('expires_at', '>', now())->count();
            if ($active >= StudioVideoLink::MAX_ACTIVE) {
                throw ValidationException::withMessages(['link' => 'Maksimal '.StudioVideoLink::MAX_ACTIVE.' link aktif per video. Cabut link lama dulu.']);
            }
            $token = bin2hex(random_bytes(32));
            $link = new StudioVideoLink;
            $link->forceFill([
                'studio_video_id' => $studio->id,
                'token' => $token,
                'token_hash' => StudioVideoLink::hashToken($token),
                'created_by_user_id' => $actor->id,
                'expires_at' => now()->addDays(StudioVideoLink::VALID_DAYS),
            ])->save();
            AuditLog::record('studio_video.link_created', $studio, ['link' => $link->public_id, 'expires_at' => $link->expires_at->toIso8601String()], $actor->id);

            return $link;
        });
    }

    public function revoke(StudioVideoLink $link, User $actor): StudioVideoLink
    {
        if ($link->revoked_at === null) {
            $link->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $actor->id])->save();
            AuditLog::record('studio_video.link_revoked', $link->studioVideo, ['link' => $link->public_id], $actor->id);
        }

        return $link;
    }

    /** Link aktif dari token di URL, atau null (salah, kedaluwarsa, dicabut). Token dicari lewat hash, tidak pernah apa adanya. */
    public function findActive(string $token): ?StudioVideoLink
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $link = StudioVideoLink::with('studioVideo.videoJobs')->where('token_hash', StudioVideoLink::hashToken($token))->first();

        return $link && $link->isActive() && $link->studioVideo ? $link : null;
    }

    /**
     * Video yang ditonton pemegang link: final bila ada, selain itu preview terbaru yang berkasnya masih tersimpan.
     *
     * @return array{path: string, label: string}|null
     */
    public function currentVideo(StudioVideo $studio): ?array
    {
        $disk = Storage::disk('local');
        if ($studio->final_video_path && ! $studio->final_deleted_at && $disk->exists($studio->final_video_path)) {
            return ['path' => $studio->final_video_path, 'label' => 'Final'];
        }
        $job = $studio->videoJobs->where('status', '!=', MarketingVideoJob::CANCELLED)
            ->filter(fn (MarketingVideoJob $job) => $job->preview_path && $disk->exists($job->preview_path))
            ->sortByDesc('version')->first();

        return $job ? ['path' => $job->preview_path, 'label' => 'Versi '.$job->version] : null;
    }

    public function addComment(StudioVideoLink $link, string $body, ?UploadedFile $photo, ?float $atSeconds): StudioVideoLinkComment
    {
        // Gambar diubah ke WebP sebelum transaksi (lambat, tanpa kunci); dibuang lagi bila kuota ternyata habis.
        $path = null;
        if ($photo) {
            $path = $link->studioVideo->videoStoragePrefix().'/komentar/'.Str::random(32).'.webp';
            Storage::disk('local')->put($path, $this->images->toWebp($photo, 1600, 82));
        }

        try {
            $comment = DB::transaction(function () use ($link, $body, $path, $atSeconds) {
                $link = StudioVideoLink::lockForUpdate()->findOrFail($link->id);
                if (! $link->isActive()) {
                    throw ValidationException::withMessages(['body' => 'Link ini sudah tidak berlaku.']);
                }
                if ($link->comments()->count() >= StudioVideoLink::MAX_COMMENTS) {
                    throw ValidationException::withMessages(['body' => 'Kuota '.StudioVideoLink::MAX_COMMENTS.' komentar untuk link ini sudah habis.']);
                }
                $video = $this->currentVideo($link->studioVideo()->with('videoJobs')->firstOrFail());
                $comment = new StudioVideoLinkComment;
                $comment->forceFill([
                    'studio_video_link_id' => $link->id,
                    'studio_video_id' => $link->studio_video_id,
                    'body' => $body,
                    'attachment_path' => $path,
                    'at_seconds' => $atSeconds,
                    'video_label' => $video['label'] ?? null,
                ])->save();

                return $comment;
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        $studio = $link->studioVideo;
        AuditLog::record('studio_video.link_commented', $studio, ['link' => $link->public_id, 'comment' => $comment->public_id, 'attachment' => (bool) $path], null);
        // Pembuat link dan pembuat video diberi tahu; komentar tidak otomatis jadi revisi.
        $event = new StaffEvent('studio_video_update', 'studio', $studio->title, 'Komentar baru dari link preview', Str::limit($body, 120));
        User::whereIn('id', array_filter(array_unique([$link->created_by_user_id, $studio->created_by_user_id])))->where('is_active', true)
            ->get()->each(fn (User $user) => $this->notifier->toUser($user, $event));

        return $comment;
    }
}
