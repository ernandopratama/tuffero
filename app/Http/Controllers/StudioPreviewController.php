<?php

namespace App\Http\Controllers;

use App\Models\StudioVideo;
use App\Models\StudioVideoLink;
use App\Models\StudioVideoLinkComment;
use App\Services\StudioVideoLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Halaman link preview Studio Video (5 Des 2026): tanpa login, hanya dengan token rahasia di URL. Menonton video terbaru dan
 * memberi maksimal 5 komentar anonim per link (teks + satu gambar yang disimpan sebagai WebP). Tidak diindeks, tanpa referer.
 */
class StudioPreviewController extends Controller
{
    private const HEADERS = ['X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private StudioVideoLinkService $links) {}

    public function show(string $token): Response
    {
        $link = $this->links->findActive($token);
        if (! $link) {
            return response()->view('studio-preview.invalid', [], 404)->withHeaders(self::HEADERS);
        }
        $studio = $link->studioVideo;
        $video = $this->links->currentVideo($studio);
        $comments = $link->comments()->get();

        return response()->view('studio-preview.show', [
            'title' => $studio->title,
            'workspace' => StudioVideo::WORKSPACES[$studio->workspace] ?? '',
            'expiresAt' => $link->expires_at,
            'video' => $video ? ['url' => url("/lihat/{$token}/video"), 'label' => $video['label']] : null,
            'data' => [
                'postUrl' => url("/lihat/{$token}/komentar"),
                'max' => StudioVideoLink::MAX_COMMENTS,
                'comments' => $comments->map(fn (StudioVideoLinkComment $c) => $this->present($c, $token))->values(),
            ],
        ])->withHeaders(self::HEADERS);
    }

    public function video(string $token): BaseResponse
    {
        $link = $this->links->findActive($token);
        $video = $link ? $this->links->currentVideo($link->studioVideo) : null;
        abort_unless($video !== null, 404);

        return response()->file(Storage::disk('local')->path($video['path']), ['Content-Type' => 'video/mp4'] + self::HEADERS);
    }

    public function attachment(string $token, string $comment): BaseResponse
    {
        $link = $this->links->findActive($token);
        $item = $link?->comments()->where('public_id', $comment)->first();
        abort_unless($item && $item->attachment_path && Storage::disk('local')->exists($item->attachment_path), 404);

        return response()->file(Storage::disk('local')->path($item->attachment_path), ['Content-Type' => 'image/webp'] + self::HEADERS);
    }

    public function comment(Request $request, string $token): JsonResponse
    {
        $link = $this->links->findActive($token);
        abort_unless($link !== null, 404);
        // Rute web: galat validasi dijawab JSON di sini, karena handler global hanya memakai JSON untuk api/*.
        try {
            return $this->storeComment($request, $link, $token);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422)->withHeaders(self::HEADERS);
        }
    }

    private function storeComment(Request $request, StudioVideoLink $link, string $token): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:1000'],
            'photo' => ['nullable', 'file', 'max:10240', 'mimetypes:image/jpeg,image/png'],
            'at' => ['nullable', 'numeric', 'min:0', 'max:36000'],
        ], [
            'body.required' => 'Tulis komentarnya dulu.',
            'body.min' => 'Komentar terlalu pendek.',
            'body.max' => 'Komentar maksimal 1.000 karakter.',
            'photo.mimetypes' => 'Gambar harus JPG atau PNG.',
            'photo.max' => 'Gambar maksimal 10 MB.',
        ]);
        // Teks disimpan polos; karakter kendali dibuang, baris baru dipertahankan.
        $body = trim((string) preg_replace('/[^\P{C}\n]+/u', '', $data['body']));
        $comment = $this->links->addComment($link, $body, $request->file('photo'), isset($data['at']) ? round((float) $data['at'], 2) : null);

        return response()->json(['comment' => $this->present($comment, $token)], 201)->withHeaders(self::HEADERS);
    }

    /** @return array<string, mixed> */
    private function present(StudioVideoLinkComment $c, string $token): array
    {
        return [
            'id' => $c->public_id,
            'body' => $c->body,
            'at' => $c->at_seconds,
            'video_label' => $c->video_label,
            'image' => $c->attachment_path ? url("/lihat/{$token}/komentar/{$c->public_id}/gambar") : null,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
