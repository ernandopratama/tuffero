<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MarketingDraftRequest;
use App\Http\Requests\Admin\MarketingGenerateRequest;
use App\Models\MarketingDraft;
use App\Models\MarketingDraftNote;
use App\Models\MarketingDraftReference;
use App\Rules\AllowedVideoUrl;
use App\Services\Marketing\MarketingModelException;
use App\Services\MarketingDraftService;
use App\Services\MarketingGenerator;
use App\Services\VideoProductionService;
use App\Support\Impersonation;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Draf konten AI Marketing (D-062, D-079). Lihat: semua role admin (`marketing_drafts.view`). Susun dan ajukan: Marketing dan
 * Super Admin (`marketing_drafts.manage`). Putuskan: Pemilik dan Super Admin (`marketing_drafts.approve`).
 * Riset tren (D-202): buat, ubah, setujui, hapus, dan lihat yang belum disetujui hanya `marketing_trends.manage` (Marketing,
 * Admin Toko, Super Admin); yang sudah disetujui terlihat oleh semua yang boleh melihat draf.
 */
class MarketingDraftController extends Controller
{
    use ApiResponse;

    public function __construct(private MarketingDraftService $drafts) {}

    public function index(Request $request): JsonResponse
    {
        $items = MarketingDraft::with(['creator:id,name', 'reviewer:id,name', 'references', 'notes.user:id,name', 'videoJobs.requester:id,name', 'captionGeneration', 'videoApprover:id,name'])
            ->when(! $request->user()->can('marketing_trends.manage'), fn ($q) => $q->where(fn ($w) => $w->where('type', '!=', 'trend_report')->orWhere('status', MarketingDraft::APPROVED)))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get();

        // Pencapaian minggu ini terhadap target: draf yang tidak ditolak dan jadwalnya jatuh di minggu berjalan.
        $week = $items->filter(fn (MarketingDraft $d) => $d->status !== MarketingDraft::REJECTED && $d->scheduled_on && $d->scheduled_on->isCurrentWeek());

        return $this->success('Drafts retrieved.', [
            'items' => $items->map($this->present(...))->values(),
            'frequency' => MarketingDraftService::frequency(),
            'ai_enabled' => MarketingGenerator::enabled(),
            // Alat dan gaya produksi video (D-166) untuk pilihan di formulir.
            'video_tools' => MarketingDraft::videoTools(),
            'voices' => config('marketing.voices'),
            'voice_default' => config('marketing.voice_default'),
            'elevenlabs' => app(VideoProductionService::class)->elevenLabs(),
            'week' => [
                'videos' => $week->where('type', 'video_script')->count(),
            ],
        ]);
    }

    public function store(MarketingDraftRequest $request): JsonResponse
    {
        $this->authorizeTypes($request, $request->input('type'));

        return $this->success('Draft created.', $this->present($this->drafts->create($request->validated(), $request->user())), 201);
    }

    /** Buat draf dengan Claude (D-079). Hasilnya draf biasa berstatus `draft`; harus diajukan dan disetujui seperti draf manual. */
    public function generate(MarketingGenerateRequest $request, MarketingGenerator $generator): JsonResponse
    {
        try {
            $draft = $generator->generate($request->validated(), $request->user());
        } catch (MarketingModelException $exception) {
            // Pesan sudah aman untuk staf: hanya jenis kegagalan, tanpa isi prompt atau jawaban.
            report($exception);

            return $this->error($exception->getMessage(), [], 503);
        }

        return $this->success('Draft generated.', $this->present($draft), 201);
    }

    public function update(MarketingDraftRequest $request, MarketingDraft $draft): JsonResponse
    {
        $this->authorizeTypes($request, $draft->type, $request->input('type'));

        return $this->success('Draft updated.', $this->present($this->drafts->update($draft, $request->validated(), $request->user())));
    }

    public function move(Request $request, MarketingDraft $draft): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['submit', 'withdraw', 'post'])],
            // Tautan posting opsional saat ditandai diposting (D-248).
            'post_url' => ['nullable', 'string', 'max:500', 'prohibited_unless:action,post', new AllowedVideoUrl],
        ]);
        $this->authorizeTypes($request, $draft->type);

        return $this->success('Draft moved.', $this->present($this->drafts->move($draft, $data['action'], $request->user(), $data['post_url'] ?? null)));
    }

    public function decide(Request $request, MarketingDraft $draft): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'note' => ['nullable', 'string', 'max:500', 'required_if:decision,reject'],
        ], ['note.required_if' => 'Tulis alasan penolakan.']);

        return $this->success('Draft decided.', $this->present($this->drafts->decide($draft, $data['decision'] === 'approve', $data['note'] ?? null, $request->user())));
    }

    /** D-202: riset tren disetujui langsung oleh Marketing (atau Admin Toko/Super Admin), tanpa diajukan ke Pemilik. */
    public function approveTrend(Request $request, MarketingDraft $draft): JsonResponse
    {
        $this->authorizeTypes($request, 'trend_report');

        return $this->success('Trend report approved.', $this->present($this->drafts->approveTrend($draft, $request->user())));
    }

    public function destroy(Request $request, MarketingDraft $draft): JsonResponse
    {
        $this->authorizeTypes($request, $draft->type);
        $this->drafts->delete($draft, $request->user());

        return $this->success('Draft deleted.');
    }

    /** Catatan tim untuk AI; storyboard disusun ulang otomatis di antrean. */
    public function storeNote(Request $request, MarketingDraft $draft): JsonResponse
    {
        return $this->success('Note added.', $this->present($this->drafts->addNote($draft, $this->noteBody($request), $request->user())), 201);
    }

    public function updateNote(Request $request, MarketingDraft $draft, MarketingDraftNote $note): JsonResponse
    {
        abort_unless((int) $note->marketing_draft_id === (int) $draft->id, 404);

        return $this->success('Note updated.', $this->present($this->drafts->updateNote($draft, $note, $this->noteBody($request), $request->user())));
    }

    public function destroyNote(Request $request, MarketingDraft $draft, MarketingDraftNote $note): JsonResponse
    {
        abort_unless((int) $note->marketing_draft_id === (int) $draft->id, 404);

        return $this->success('Note deleted.', $this->present($this->drafts->deleteNote($draft, $note, $request->user())));
    }

    private function noteBody(Request $request): string
    {
        return $request->validate(['body' => ['required', 'string', 'max:1000']], ['body.required' => 'Tulis catatannya.', 'body.max' => 'Catatan maksimal 1000 karakter.'])['body'];
    }

    /** Bahan draf video: foto JPG/PNG maks. 10 MB atau video MP4/MOV; `scene` diisi untuk bahan per adegan. */
    public function storeReference(Request $request, MarketingDraft $draft): JsonResponse
    {
        $videoMb = intdiv((int) config('marketing.reference_video_max_kb'), 1024);
        $data = $request->validate(
            [
                'file' => ['required', 'file', 'mimetypes:'.implode(',', array_keys(MarketingDraftReference::TYPES)), 'max:'.config('marketing.reference_video_max_kb')],
                'scene' => ['nullable', 'integer', 'min:1', 'max:'.MarketingDraft::MAX_REFERENCES],
            ],
            ['file.required' => 'Pilih foto atau video.', 'file.mimetypes' => 'Bahan harus foto JPG/PNG atau video MP4/MOV.', 'file.max' => "Bahan maksimal {$videoMb} MB."],
        );
        // Foto tetap maksimal 10 MB; batas besar hanya untuk video.
        if (str_starts_with((string) $request->file('file')->getMimeType(), 'image/') && $request->file('file')->getSize() > 10240 * 1024) {
            throw ValidationException::withMessages(['file' => 'Foto maksimal 10 MB.']);
        }

        return $this->success('Reference added.', $this->present($this->drafts->addReference($draft, $request->file('file'), $request->user(), isset($data['scene']) ? (int) $data['scene'] : null)), 201);
    }

    /** Bahan hanya terbuka bagi akun admin yang boleh melihat draf; bahan dari draf lain menjawab 404. */
    public function showReference(MarketingDraft $draft, MarketingDraftReference $reference): Response
    {
        abort_unless((int) $reference->marketing_draft_id === (int) $draft->id && Storage::disk('local')->exists($reference->path), 404);

        return Storage::disk('local')->response($reference->path, null, ['Content-Type' => $reference->mime, 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroyReference(Request $request, MarketingDraft $draft, MarketingDraftReference $reference): JsonResponse
    {
        abort_unless((int) $reference->marketing_draft_id === (int) $draft->id, 404);

        return $this->success('Reference deleted.', $this->present($this->drafts->deleteReference($draft, $reference, $request->user())));
    }

    /** Riset tren butuh `marketing_trends.manage`; jenis lain butuh `marketing_drafts.manage` (rute menerima salah satunya). */
    private function authorizeTypes(Request $request, ?string ...$types): void
    {
        foreach (array_unique(array_filter($types)) as $type) {
            abort_unless($request->user()->can($type === 'trend_report' ? 'marketing_trends.manage' : 'marketing_drafts.manage'), 403);
        }
    }

    /** @return array<string, mixed> */
    private function present(MarketingDraft $draft): array
    {
        $draft->loadMissing(['creator:id,name', 'reviewer:id,name', 'references', 'notes.user:id,name', 'studioVideo:id,public_id,marketing_draft_id']);

        return [
            'id' => $draft->public_id,
            'number' => $draft->number,
            ...$draft->only(['type', 'platform', 'title', 'body', 'sources', 'source_period', 'status', 'origin', 'review_note', 'duration_seconds', 'music_note', 'visual_mode', 'video_tool', 'video_style', 'voice', 'narration', 'with_mascot', 'storyboard', 'storyboard_status', 'storyboard_error']),
            'video' => $draft->type === 'video_script' ? VideoProductionController::present($draft) : null,
            // D-210: video draf ini dibuat di Studio Video (pintu dari Draf Konten).
            'studio_video_id' => $draft->type === 'video_script' ? $draft->studioVideo?->public_id : null,
            'storyboard_at' => $draft->storyboard_at,
            'max_references' => $draft->maxReferences(),
            // Bahan tambahan (tanpa `scene`) dan bahan per adegan; urutan sama dengan nomor "foto N" di storyboard.
            'references' => $draft->orderedReferences()->map(fn (MarketingDraftReference $reference) => [
                'id' => $reference->public_id, 'kind' => $reference->kind, 'scene' => $reference->scene, 'name' => $reference->original_name,
                'url' => "/api/v1/admin/marketing-drafts/{$draft->public_id}/references/{$reference->public_id}",
            ])->values(),
            'notes' => $draft->notes->map(fn ($note) => ['id' => $note->public_id, 'body' => $note->body, 'author' => $note->user?->name, 'created_at' => $note->created_at])->values(),
            'scheduled_on' => $draft->scheduled_on?->toDateString(),
            'created_at' => $draft->created_at,
            'submitted_at' => $draft->submitted_at,
            'reviewed_at' => $draft->reviewed_at,
            'posted_at' => $draft->posted_at,
            'post_url' => $draft->post_url,
            'creator' => $draft->creator?->name,
            'reviewer' => Impersonation::actorName($draft->reviewer, $draft, ['marketing_draft.approved', 'marketing_draft.rejected', 'marketing_draft.trend_approved']),
        ];
    }
}
