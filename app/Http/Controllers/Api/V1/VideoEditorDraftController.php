<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MarketingDraft;
use App\Models\MarketingDraftReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bahan editor video di laptop (D-163), dijaga token `VIDEO_EDITOR_TOKEN` (middleware HermesToken:video). Hanya baca, hanya
 * draf skrip video yang sudah disetujui dan storyboard-nya siap: draf lain menjawab 404. Tidak ada data pelanggan, pesanan,
 * atau penulis. Publikasi tetap manual (BR-19): endpoint ini tidak mengubah status apa pun.
 */
class VideoEditorDraftController extends Controller
{
    public function index(): JsonResponse
    {
        $items = $this->ready()->orderBy('scheduled_on')->orderBy('number')->limit(100)->get()
            ->map(fn (MarketingDraft $draft) => [
                'id' => $draft->public_id,
                'number' => $draft->number,
                'title' => $draft->title,
                'platform' => $draft->platform,
                'scheduled_on' => $draft->scheduled_on?->toDateString(),
                'video_tool' => $draft->video_tool,
                'video_style' => $draft->video_style,
                'storyboard_at' => $draft->storyboard_at,
            ])->values();

        return response()->json(['success' => true, 'message' => 'Drafts retrieved.', 'data' => $items]);
    }

    public function show(string $draft): JsonResponse
    {
        $draft = $this->find($draft);

        return response()->json(['success' => true, 'message' => 'Draft retrieved.', 'data' => [
            'id' => $draft->public_id,
            'number' => $draft->number,
            'title' => $draft->title,
            'platform' => $draft->platform,
            'scheduled_on' => $draft->scheduled_on?->toDateString(),
            'duration_seconds' => $draft->duration_seconds ?? 30,
            'visual_mode' => $draft->visual_mode,
            'video_tool' => $draft->video_tool,
            'video_style' => $draft->video_style,
            'with_mascot' => (bool) $draft->with_mascot,
            'music_note' => $draft->music_note,
            'storyboard' => $draft->storyboard,
            'storyboard_at' => $draft->storyboard_at,
            // Bahan tambahan dulu (nomor = "foto N" di storyboard), lalu bahan per adegan (`scene`)
            'references' => $draft->orderedReferences()->map(fn (MarketingDraftReference $reference, int $i) => [
                'number' => $i + 1,
                'id' => $reference->public_id,
                'kind' => $reference->kind,
                'scene' => $reference->scene,
                'name' => $reference->original_name,
                'extension' => $reference->extension(),
                'url' => "/api/v1/integrations/video-editor/drafts/{$draft->public_id}/references/{$reference->public_id}",
            ]),
        ]]);
    }

    public function reference(string $draft, string $reference): Response
    {
        $draft = $this->find($draft);
        $file = $draft->references->firstWhere('public_id', $reference);
        abort_unless($file && Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->response($file->path, null, ['Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** @return Builder<MarketingDraft> */
    private function ready()
    {
        return MarketingDraft::query()
            ->where('type', 'video_script')
            ->where('status', MarketingDraft::APPROVED)
            ->where('storyboard_status', MarketingDraft::STORYBOARD_READY);
    }

    private function find(string $publicId): MarketingDraft
    {
        return $this->ready()->with('references')->where('public_id', $publicId)->firstOrFail();
    }
}
