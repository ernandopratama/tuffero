<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\MarketingDraft;
use App\Models\StudioVideo;
use App\Models\User;
use App\Services\CaptionGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Caption untuk video final yang disetujui (D-166 draf Marketing, D-167 Studio Video), lewat Generator Caption yang sudah ada (tiga
 * variasi). Brief draf disusun dari judul, hook, narasi, dan saran caption storyboard; brief studio dari judul dan prompt, tanpa
 * aturan brand Tuffero. Tidak ada data pelanggan atau pesanan. Gagal tidak menggagalkan video: alasannya disimpan dan bisa dibuat
 * ulang dari dashboard.
 */
class GenerateVideoCaption implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public function __construct(public int $draftId, public int $userId, public bool $studio = false) {}

    public function handle(CaptionGenerator $captions): void
    {
        $subject = $this->studio ? StudioVideo::find($this->draftId) : MarketingDraft::find($this->draftId);
        $actor = User::find($this->userId);
        if (! $subject || ! $actor || ! $subject->final_video_path) {
            return;
        }

        try {
            $input = ['platform' => $subject->platform ?: 'instagram', 'tone' => null, 'brief' => self::brief($subject)];
            $generation = $captions->generate($input, $actor, brand: ! $this->studio);
            $subject->forceFill(['caption_generation_id' => $generation->id, 'caption_error' => null])->save();
            AuditLog::record($subject->videoAuditPrefix().'.video_caption_generated', $subject, ['caption_generation_id' => $generation->id], $actor->id);
        } catch (Throwable $e) {
            Log::warning('Caption video gagal', ['subject' => $subject->videoFileName(), 'reason' => $e->getMessage()]);
            $subject->forceFill(['caption_error' => Str::limit('Caption belum bisa dibuat: '.$e->getMessage(), 290)])->save();
        }
    }

    /** Brief Generator Caption (maks 2000 karakter): isi video yang benar-benar diucapkan dan tampil, bukan perintah. */
    public static function brief(MarketingDraft|StudioVideo $draft): string
    {
        if ($draft instanceof StudioVideo) {
            return Str::limit(implode("\n", [
                'Judul video: '.$draft->title,
                $draft->narration ? 'Bahasa narasi: '.(config('marketing.studio_languages')[$draft->narration_language] ?? $draft->narration_language) : 'Video tanpa narasi.',
                'Isi video menurut permintaan pembuat: '.Str::limit($draft->prompt, 1500),
            ]), 1990);
        }

        $board = is_array($draft->storyboard) ? $draft->storyboard : [];
        $lines = array_filter(array_map(fn ($scene) => is_array($scene) ? trim((string) ($scene['voice_over'] ?? $scene['on_screen_text'] ?? '')) : '', $board['scenes'] ?? []));

        return Str::limit(implode("\n", array_filter([
            'Judul video: '.$draft->title,
            ($board['hook'] ?? null) ? 'Hook: '.$board['hook'] : null,
            $lines ? "Narasi dan teks di video:\n- ".implode("\n- ", $lines) : 'Ide: '.Str::limit((string) $draft->body, 800),
            ($board['caption'] ?? null) ? 'Saran caption dari storyboard: '.$board['caption'] : null,
        ])), 1990);
    }
}
