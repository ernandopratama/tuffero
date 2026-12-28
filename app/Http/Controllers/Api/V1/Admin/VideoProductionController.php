<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\MarketingDraft;
use App\Models\MarketingVideoJob;
use App\Models\StudioVideo;
use App\Models\StudioVideoAsset;
use App\Services\VideoProductionService;
use App\Support\Impersonation;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Produksi video dari draf (D-166). Mulai, revisi lewat prompt, setujui hasil, dan batalkan: Marketing dan Super Admin
 * (`marketing_drafts.manage` + MFA). Menonton preview dan mengunduh hasil: semua akun yang boleh melihat draf
 * (`marketing_drafts.view`). File dari draf lain menjawab 404. Auto post belum ada (BR-19): tidak ada endpoint posting.
 * Metode `*For` dipakai bersama StudioVideoController (D-167) untuk subjek Studio Video.
 */
class VideoProductionController extends Controller
{
    use ApiResponse;

    public function __construct(protected VideoProductionService $videos) {}

    public function start(Request $request, MarketingDraft $draft): JsonResponse
    {
        return $this->done('Video production started.', $this->videos->start($draft, $request->user()), 201);
    }

    public function revise(Request $request, MarketingDraft $draft): JsonResponse
    {
        return $this->reviseFor($request, $draft);
    }

    protected function reviseFor(Request $request, MarketingDraft|StudioVideo $draft): JsonResponse
    {
        $max = (int) config('marketing.revision_prompt_max');
        $prompt = $request->validate(
            ['prompt' => ['required', 'string', 'min:3', "max:{$max}"]],
            ['prompt.required' => 'Tulis revisi atau jawabannya.', 'prompt.min' => 'Revisi terlalu pendek.', 'prompt.max' => "Revisi maksimal {$max} karakter."],
        )['prompt'];

        return $this->done('Revision queued.', $this->videos->revise($draft, trim($prompt), $request->user()), 201);
    }

    /** Lampiran acuan revisi video draf (D-182): aturan berkas sama dengan bahan Studio Video. */
    public function storeDraftAsset(Request $request, MarketingDraft $draft): JsonResponse
    {
        $request->validate(
            ['file' => ['required', 'file', 'max:'.(int) config('marketing.video_max_kb'), 'mimetypes:'.implode(',', array_keys(VideoProductionService::STUDIO_ASSET_TYPES))]],
            ['file.required' => 'Pilih berkas.', 'file.mimetypes' => 'Berkas harus foto JPG/PNG, video MP4/MOV/WebM, PDF, atau teks TXT.', 'file.max' => 'Berkas terlalu besar.'],
        );
        if ($draft->type !== 'video_script' || ! in_array($draft->status, ['approved', 'posted'], true)) {
            throw ValidationException::withMessages(['file' => 'Lampiran hanya untuk video dari draf yang sudah disetujui.']);
        }

        return $this->done('Asset added.', $this->videos->addStudioAsset($draft, $request->file('file'), $request->user()), 201);
    }

    public function showDraftAsset(MarketingDraft $draft, StudioVideoAsset $asset): Response
    {
        abort_unless((int) $asset->marketing_draft_id === (int) $draft->id && Storage::disk('local')->exists($asset->path), 404);

        // Hanya foto dan video yang ditampilkan langsung; PDF dan teks selalu diunduh.
        return $asset->kind === 'image' || $asset->kind === 'video'
            ? Storage::disk('local')->response($asset->path, $asset->original_name, ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff'])
            : Storage::disk('local')->download($asset->path, $asset->original_name, ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroyDraftAsset(Request $request, MarketingDraft $draft, StudioVideoAsset $asset): JsonResponse
    {
        return $this->done('Asset deleted.', $this->videos->deleteStudioAsset($draft, $asset, $request->user()));
    }

    public function approve(Request $request, MarketingDraft $draft): JsonResponse
    {
        return $this->done('Video approved.', $this->videos->approve($draft, $request->user()));
    }

    public function base(Request $request, MarketingDraft $draft): JsonResponse
    {
        return $this->baseFor($request, $draft);
    }

    /** Rollback ke preview versi lama atau kembali ke versi terakhir (`version` null), D-170. */
    protected function baseFor(Request $request, MarketingDraft|StudioVideo $draft): JsonResponse
    {
        $version = $request->validate(['version' => ['present', 'nullable', 'integer', 'min:1']])['version'];

        return $this->done('Video version selected.', $this->videos->selectBase($draft, $version === null ? null : (int) $version, $request->user()));
    }

    public function cancel(Request $request, MarketingDraft $draft, MarketingVideoJob $job): JsonResponse
    {
        return $this->done('Video job cancelled.', $this->videos->cancel($draft, $job, $request->user()));
    }

    public function caption(Request $request, MarketingDraft $draft): JsonResponse
    {
        return $this->done('Caption regenerated.', $this->videos->regenerateCaption($draft, $request->user()));
    }

    /** Preview satu versi. BinaryFileResponse mendukung Range, jadi pemutar bisa menggeser waktu tanpa mengunduh semuanya. */
    public function preview(MarketingDraft $draft, MarketingVideoJob $job): BinaryFileResponse
    {
        return $this->previewFor($draft, $job);
    }

    protected function previewFor(MarketingDraft|StudioVideo $draft, MarketingVideoJob $job): BinaryFileResponse
    {
        abort_unless((int) $job->{$draft::videoJobKey()} === (int) $draft->id && $job->preview_path && Storage::disk('local')->exists($job->preview_path), 404);

        return response()->file(Storage::disk('local')->path($job->preview_path), ['Content-Type' => 'video/mp4', 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Hasil final: `video` (MP4) atau `cover` (WebP), diputar di halaman atau diunduh dengan ?download=1. */
    public function file(Request $request, MarketingDraft $draft, string $kind): BinaryFileResponse
    {
        return $this->fileFor($request, $draft, $kind);
    }

    protected function fileFor(Request $request, MarketingDraft|StudioVideo $draft, string $kind): BinaryFileResponse
    {
        $path = ['video' => $draft->final_video_path, 'cover' => $draft->final_cover_path][$kind] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        $type = $kind === 'video' ? 'video/mp4' : 'image/webp';
        $headers = ['Content-Type' => $type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        $full = Storage::disk('local')->path($path);

        if ($request->boolean('download')) {
            $name = sprintf('%s-%s.%s', $draft->videoFileName(), $kind === 'video' ? 'video' : 'cover', $kind === 'video' ? 'mp4' : 'webp');

            return response()->download($full, $name, $headers);
        }

        return response()->file($full, $headers);
    }

    protected function done(string $message, MarketingDraft|StudioVideo $draft, int $status = 200): JsonResponse
    {
        return $this->success($message, ['video' => self::present($draft)], $status);
    }

    /**
     * Blok `video` untuk dashboard: keadaan, alat dan gaya, riwayat versi (tanpa path file), final, dan caption.
     *
     * @return array<string, mixed>
     */
    public static function present(MarketingDraft|StudioVideo $draft): array
    {
        $draft->loadMissing(['videoJobs.requester:id,name', 'captionGeneration', 'videoApprover:id,name']);
        $base = $draft->videoApiBase();

        return [
            'state' => $draft->videoState(),
            'jobs' => $draft->videoJobs->map(fn (MarketingVideoJob $job) => [
                'id' => $job->public_id,
                'version' => $job->version,
                'base_version' => $job->base_version,
                'kind' => $job->kind,
                'status' => $job->status,
                'stage' => $job->stage,
                'message' => $job->message,
                'progress' => $job->progress,
                'prompt' => $job->prompt,
                'question' => $job->question,
                'error' => $job->error,
                'requester' => $job->requester?->name,
                'preview_url' => $job->preview_path ? "{$base}/jobs/{$job->public_id}/preview" : null,
                // Storyboard Rekaman staf (D-211): bingkai lewat URL, path server tidak dikirim.
                'storyboard' => $job->storyboard ? [
                    'musik' => $job->storyboard['musik'] ?? null,
                    'musik_mulai' => $job->storyboard['musik_mulai'] ?? null,
                    'catatan' => $job->storyboard['catatan'] ?? null,
                    'adegan' => array_map(fn (array $scene, int $i) => [
                        ...array_diff_key($scene, ['bingkai' => true]),
                        'frame_url' => ! empty($scene['bingkai']) ? "{$base}/jobs/{$job->public_id}/storyboard/".($i + 1) : null,
                    ], $job->storyboard['adegan'] ?? [], array_keys($job->storyboard['adegan'] ?? [])),
                ] : null,
                'storyboard_approved_at' => $job->storyboard_approved_at,
                // Pemakaian AI Claude Code (D-169): perkiraan setara harga API, bukan tagihan bila memakai langganan.
                'ai' => $job->ai_cost_usd === null ? null : [
                    'cost_usd' => (float) $job->ai_cost_usd,
                    'tokens_in' => collect($job->ai_usage['models'] ?? [])->sum(fn ($m) => $m['input'] + $m['cache_read'] + $m['cache_write']),
                    'tokens_out' => collect($job->ai_usage['models'] ?? [])->sum('output'),
                    'models' => collect($job->ai_usage['models'] ?? [])->map(fn ($m) => ['name' => $m['name'], 'cost_usd' => $m['cost_usd']])->values(),
                    'turns' => $job->ai_usage['turns'] ?? null,
                    'duration_ms' => $job->ai_usage['duration_ms'] ?? null,
                ],
                'created_at' => $job->created_at,
                'heartbeat_at' => $job->heartbeat_at,
                'finished_at' => $job->finished_at,
            ])->values(),
            // Versi lama yang dipilih sebagai dasar revisi atau final (rollback, D-170); null = versi terakhir.
            'base_version' => $draft->video_base_version,
            'final' => $draft->final_video_path ? [
                'video_url' => "{$base}/final/video",
                'cover_url' => "{$base}/final/cover",
                'size' => $draft->final_video_size,
                'uploaded_at' => $draft->final_uploaded_at,
                'delete_at' => $draft->final_uploaded_at?->copy()->addDays((int) config('marketing.final_keep_days')),
            ] : null,
            'final_deleted_at' => $draft->final_deleted_at,
            'ai_cost_usd' => round((float) $draft->videoJobs->sum('ai_cost_usd'), 4),
            'approved_by' => Impersonation::actorName($draft->videoApprover, $draft, [$draft->videoAuditPrefix().'.video_approved']),
            'approved_at' => $draft->video_approved_at,
            'captions' => $draft->captionGeneration?->captions,
            'caption_platform' => $draft->captionGeneration?->platform,
            'caption_error' => $draft->caption_error,
            // Lampiran acuan revisi draf (D-182); Studio Video menampilkan bahannya lewat presentStudio.
            ...($draft instanceof MarketingDraft ? self::draftAssets($draft) : []),
        ];
    }

    /** @return array<string, mixed> */
    private static function draftAssets(MarketingDraft $draft): array
    {
        $draft->loadMissing('assets');

        return [
            'max_assets' => StudioVideoAsset::MAX_PER_VIDEO,
            'assets' => $draft->assets->map(fn (StudioVideoAsset $asset) => [
                'id' => $asset->public_id, 'kind' => $asset->kind, 'name' => $asset->original_name, 'size' => $asset->size_bytes,
                'url' => "{$draft->videoApiBase()}/assets/{$asset->public_id}",
            ])->values(),
            'assets_delete_at' => $draft->final_uploaded_at && $draft->assets->isNotEmpty() ? $draft->final_uploaded_at->copy()->addDays((int) config('marketing.asset_keep_days')) : null,
        ];
    }
}
