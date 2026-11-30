<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Requests\Admin\StudioVideoRequest;
use App\Models\AuditLog;
use App\Models\MarketingDraft;
use App\Models\MarketingVideoJob;
use App\Models\StudioVideo;
use App\Models\StudioVideoAsset;
use App\Services\VideoProductionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Studio Video (D-167): Pemilik dan Super Admin membuat video bebas dari prompt (tidak harus tentang Tuffero). Semua rute dijaga
 * `studio.manage` + MFA. Produksi (mulai, revisi, setujui, batal, caption, preview, unduh) sama dengan draf Marketing lewat metode
 * bersama VideoProductionController. Tidak ada auto post (BR-19).
 */
class StudioVideoController extends VideoProductionController
{
    private const LIST = 100;

    public function index(): JsonResponse
    {
        $items = StudioVideo::with(['creator:id,name', 'videoJobs.requester:id,name', 'captionGeneration', 'videoApprover:id,name', 'assets'])
            ->orderByDesc('id')->limit(self::LIST)->get();

        return $this->success('Studio videos retrieved.', [
            'tools' => StudioVideo::tools(),
            'languages' => config('marketing.studio_languages'),
            'platforms' => MarketingDraft::PLATFORMS,
            'prompt_max' => (int) config('marketing.studio_prompt_max'),
            'items' => $items->map(fn (StudioVideo $studio) => self::presentStudio($studio))->values(),
        ]);
    }

    /** Satu video untuk halaman detail, plus daftar alat dan bahasa untuk label. */
    public function show(StudioVideo $studio): JsonResponse
    {
        $studio->load(['creator:id,name', 'videoJobs.requester:id,name', 'captionGeneration', 'videoApprover:id,name', 'assets']);

        return $this->success('Studio video retrieved.', [
            'tools' => StudioVideo::tools(),
            'languages' => config('marketing.studio_languages'),
            'platforms' => MarketingDraft::PLATFORMS,
            'item' => self::presentStudio($studio),
        ]);
    }

    public function store(StudioVideoRequest $request): JsonResponse
    {
        $studio = new StudioVideo($request->studio());
        $studio->forceFill(['created_by_user_id' => $request->user()->id])->save();
        AuditLog::record('studio_video.created', $studio, ['tool' => $studio->video_tool, 'style' => $studio->video_style], $request->user()->id);

        return $this->success('Studio video created.', ['item' => self::presentStudio($studio)], 201);
    }

    /** Isian hanya bisa diubah sebelum produksi dimulai atau setelah gagal; selebihnya lewat revisi prompt. */
    public function update(StudioVideoRequest $request, StudioVideo $studio): JsonResponse
    {
        if (! in_array($studio->videoState(), ['idle', 'failed'], true)) {
            throw ValidationException::withMessages(['video' => 'Video sedang atau sudah diproduksi. Ubah lewat revisi prompt.']);
        }
        $studio->update($request->studio());
        AuditLog::record('studio_video.updated', $studio, ['tool' => $studio->video_tool, 'style' => $studio->video_style], $request->user()->id);

        return $this->success('Studio video updated.', ['item' => self::presentStudio($studio->refresh())]);
    }

    public function destroy(Request $request, StudioVideo $studio): JsonResponse
    {
        $this->videos->destroyStudio($studio, $request->user());

        return $this->success('Studio video deleted.');
    }

    /** Bahan (D-168): foto, video, PDF, atau catatan teks yang dipakai laptop editor. Jenis diperiksa dari isi berkas di service. */
    public function storeAsset(Request $request, StudioVideo $studio): JsonResponse
    {
        $request->validate(
            ['file' => ['required', 'file', 'max:'.(int) config('marketing.video_max_kb'), 'mimetypes:'.implode(',', array_keys(VideoProductionService::STUDIO_ASSET_TYPES))]],
            ['file.required' => 'Pilih berkas.', 'file.mimetypes' => 'Berkas harus foto JPG/PNG, video MP4/MOV/WebM, PDF, atau teks TXT.', 'file.max' => 'Berkas terlalu besar.'],
        );

        return $this->success('Asset added.', ['item' => self::presentStudio($this->videos->addStudioAsset($studio, $request->file('file'), $request->user()))], 201);
    }

    public function showAsset(StudioVideo $studio, StudioVideoAsset $asset): Response
    {
        abort_unless((int) $asset->studio_video_id === (int) $studio->id && Storage::disk('local')->exists($asset->path), 404);

        // Hanya foto dan video yang ditampilkan langsung; PDF dan teks selalu diunduh.
        return $asset->kind === 'image' || $asset->kind === 'video'
            ? Storage::disk('local')->response($asset->path, $asset->original_name, ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff'])
            : Storage::disk('local')->download($asset->path, $asset->original_name, ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroyAsset(Request $request, StudioVideo $studio, StudioVideoAsset $asset): JsonResponse
    {
        return $this->success('Asset deleted.', ['item' => self::presentStudio($this->videos->deleteStudioAsset($studio, $asset, $request->user()))]);
    }

    public function startStudio(Request $request, StudioVideo $studio): JsonResponse
    {
        return $this->done('Video production started.', $this->videos->start($studio, $request->user()), 201);
    }

    public function reviseStudio(Request $request, StudioVideo $studio): JsonResponse
    {
        return $this->reviseFor($request, $studio);
    }

    public function approveStudio(Request $request, StudioVideo $studio): JsonResponse
    {
        return $this->done('Video approved.', $this->videos->approve($studio, $request->user()));
    }

    public function baseStudio(Request $request, StudioVideo $studio): JsonResponse
    {
        return $this->baseFor($request, $studio);
    }

    public function cancelStudio(Request $request, StudioVideo $studio, MarketingVideoJob $job): JsonResponse
    {
        return $this->done('Video job cancelled.', $this->videos->cancel($studio, $job, $request->user()));
    }

    public function captionStudio(Request $request, StudioVideo $studio): JsonResponse
    {
        return $this->done('Caption regenerated.', $this->videos->regenerateCaption($studio, $request->user()));
    }

    public function previewStudio(StudioVideo $studio, MarketingVideoJob $job): BinaryFileResponse
    {
        return $this->previewFor($studio, $job);
    }

    public function fileStudio(Request $request, StudioVideo $studio, string $kind): BinaryFileResponse
    {
        return $this->fileFor($request, $studio, $kind);
    }

    /** @return array<string, mixed> */
    public static function presentStudio(StudioVideo $studio): array
    {
        $studio->loadMissing('creator:id,name');

        return [
            'id' => $studio->public_id,
            'title' => $studio->title,
            'prompt' => $studio->prompt,
            'video_tool' => $studio->video_tool,
            'video_style' => $studio->video_style,
            'narration' => $studio->narration,
            'narration_language' => $studio->narration_language,
            'platform' => $studio->platform,
            'creator' => $studio->creator?->name,
            'created_at' => $studio->created_at,
            'max_assets' => StudioVideoAsset::MAX_PER_VIDEO,
            'assets' => $studio->assets->map(fn (StudioVideoAsset $asset) => [
                'id' => $asset->public_id,
                'kind' => $asset->kind,
                'name' => $asset->original_name,
                'size' => $asset->size_bytes,
                'url' => "/api/v1/admin/studio-videos/{$studio->public_id}/assets/{$asset->public_id}",
            ])->values(),
            // Bahan dihapus otomatis sekian hari setelah final diunggah (D-170).
            'assets_delete_at' => $studio->final_uploaded_at && $studio->assets->isNotEmpty() ? $studio->final_uploaded_at->copy()->addDays((int) config('marketing.asset_keep_days')) : null,
            'video' => self::present($studio),
            // Gambar kecil untuk kartu daftar: cover final, atau preview terakhir (diputar sebagai bingkai pertama).
            'thumb' => $studio->final_cover_path
                ? ['type' => 'image', 'url' => $studio->videoApiBase().'/final/cover']
                : (($job = $studio->videoJobs->whereNotNull('preview_path')->sortByDesc('version')->first())
                    ? ['type' => 'video', 'url' => $studio->videoApiBase()."/jobs/{$job->public_id}/preview"]
                    : null),
        ];
    }
}
