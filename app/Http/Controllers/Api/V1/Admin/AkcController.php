<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AkcStoryRequest;
use App\Models\AkcCaption;
use App\Models\AkcProfile;
use App\Models\AkcResearch;
use App\Models\AkcStory;
use App\Models\AuditLog;
use App\Services\AkcCaptionGenerator;
use App\Services\AkcOverviewService;
use App\Services\AkcResearchGenerator;
use App\Services\AkcStoryService;
use App\Services\Marketing\MarketingModelException;
use App\Support\Impersonation;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Modul Alur Kisah Cerita (D-188), terpisah dari data Tuffero. Lihat: Admin AKC, Pemilik, Super Admin (`akc.view`).
 * Susun dan ajukan: Admin AKC dan Super Admin (`akc.manage`). Putuskan: Pemilik dan Super Admin (`akc.approve`).
 */
class AkcController extends Controller
{
    use ApiResponse;

    public function __construct(private AkcStoryService $stories) {}

    /** Ringkasan AKC (bentuk data sama dengan Ringkasan Tuffero). */
    public function overview(Request $request, AkcOverviewService $overview): JsonResponse
    {
        return $this->success('Overview retrieved.', $overview->build($request->user()));
    }

    public function stories(): JsonResponse
    {
        $items = AkcStory::with(['creator:id,name', 'reviewer:id,name'])->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get();

        return $this->success('Stories retrieved.', [
            'items' => $items->map($this->present(...))->values(),
            'formats' => AkcStory::FORMATS,
            'max_slides' => AkcStory::MAX_SLIDES,
            'max_caption' => AkcStory::MAX_CAPTION,
        ]);
    }

    public function store(AkcStoryRequest $request): JsonResponse
    {
        return $this->success('Story created.', $this->present($this->stories->create($request->validated(), $request->user())), 201);
    }

    public function update(AkcStoryRequest $request, AkcStory $story): JsonResponse
    {
        return $this->success('Story updated.', $this->present($this->stories->update($story, $request->validated(), $request->user())));
    }

    public function move(Request $request, AkcStory $story): JsonResponse
    {
        $action = $request->validate(['action' => ['required', Rule::in(array_keys(AkcStoryService::MOVES))]])['action'];

        return $this->success('Story moved.', $this->present($this->stories->move($story, $action, $request->user())));
    }

    public function decide(Request $request, AkcStory $story): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'note' => ['nullable', 'string', 'max:500', 'required_if:decision,reject'],
        ], ['note.required_if' => 'Tulis alasan penolakan.']);

        return $this->success('Story decided.', $this->present($this->stories->decide($story, $data['decision'] === 'approve', $data['note'] ?? null, $request->user())));
    }

    public function destroy(Request $request, AkcStory $story): JsonResponse
    {
        $this->stories->delete($story, $request->user());

        return $this->success('Story deleted.');
    }

    public function research(): JsonResponse
    {
        $items = AkcResearch::with('requester:id,name')->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get();

        return $this->success('Research retrieved.', [
            'items' => $items->map(fn (AkcResearch $r) => [
                'id' => $r->public_id,
                ...$r->only(['title', 'body', 'sources', 'source_period', 'origin', 'brief']),
                'requester' => $r->requester?->name,
                'created_at' => $r->created_at,
            ])->values(),
            'ai_enabled' => AkcResearchGenerator::enabled(),
        ]);
    }

    /** Riset AI dengan pencarian web (D-188 tahap 3); bisa memakan sampai 2 menit. */
    public function generateResearch(Request $request, AkcResearchGenerator $generator): JsonResponse
    {
        $brief = $request->validate(['brief' => ['nullable', 'string', 'max:1000']])['brief'] ?? null;

        try {
            $generator->generate(filled($brief) ? $brief : null, $request->user());
        } catch (MarketingModelException $exception) {
            // Pesan sudah aman untuk staf: hanya jenis kegagalan, tanpa isi prompt atau jawaban.
            report($exception);

            return $this->error($exception->getMessage(), [], 503);
        }

        return $this->research()->setStatusCode(201);
    }

    public function destroyResearch(Request $request, AkcResearch $research): JsonResponse
    {
        AuditLog::record('akc_research.deleted', $research, ['title' => $research->title], $request->user()->id);
        $research->delete();

        return $this->success('Research deleted.');
    }

    /** Generator Caption AKC: riwayat 30 terakhir dan daftar cerita untuk dipilih sebagai bahan. */
    public function captions(): JsonResponse
    {
        $items = AkcCaption::with(['user:id,name', 'story:id,public_id,number,title'])->orderByDesc('created_at')->orderByDesc('id')->limit(30)->get();
        $stories = AkcStory::orderByDesc('id')->limit(100)->get(['id', 'public_id', 'number', 'format', 'title', 'body', 'caption', 'status']);

        return $this->success('Captions retrieved.', [
            'items' => $items->map(fn (AkcCaption $c) => $this->presentCaption($c))->values(),
            'stories' => $stories->map(fn (AkcStory $s) => ['id' => $s->public_id, ...$s->only(['number', 'format', 'title', 'body', 'caption', 'status'])])->values(),
            'ai_enabled' => AkcResearchGenerator::enabled(),
        ]);
    }

    public function generateCaptions(Request $request, AkcCaptionGenerator $generator): JsonResponse
    {
        $data = $request->validate([
            'story' => ['nullable', 'string', 'size:26'],
            'format' => ['required', Rule::in(array_keys(AkcStory::FORMATS))],
            'brief' => ['required', 'string', 'min:10', 'max:4000'],
        ]);
        $story = filled($data['story'] ?? null) ? AkcStory::where('public_id', $data['story'])->firstOrFail() : null;

        try {
            $caption = $generator->generate(['format' => $data['format'], 'brief' => $data['brief']], $story, $request->user());
        } catch (MarketingModelException $exception) {
            // Pesan sudah aman untuk staf: hanya jenis kegagalan, tanpa isi prompt atau jawaban.
            report($exception);

            return $this->error($exception->getMessage(), [], 503);
        }

        return $this->success('Captions generated.', $this->presentCaption($caption), 201);
    }

    /** Pasang satu variasi ke caption cerita. Hanya cerita Draf atau Ditolak (dicek ulang di AkcStoryService, tercatat audit). */
    public function applyCaption(Request $request, AkcCaption $caption): JsonResponse
    {
        $data = $request->validate([
            'story' => ['required', 'string', 'size:26'],
            'index' => ['required', 'integer', 'min:0', 'max:'.(count($caption->captions) - 1)],
        ]);
        $story = AkcStory::where('public_id', $data['story'])->firstOrFail();

        return $this->success('Caption applied.', $this->present($this->stories->update($story, ['caption' => $caption->captions[$data['index']]], $request->user())));
    }

    public function destroyCaption(Request $request, AkcCaption $caption): JsonResponse
    {
        AuditLog::record('akc_caption.deleted', $caption, ['format' => $caption->format], $request->user()->id);
        $caption->delete();

        return $this->success('Caption deleted.');
    }

    public function profile(): JsonResponse
    {
        return $this->success('Profile retrieved.', $this->presentProfile(AkcProfile::current()));
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'niche' => ['nullable', 'string', 'max:2000'],
            'audience' => ['nullable', 'string', 'max:2000'],
            'tone' => ['nullable', 'string', 'max:2000'],
            'avoid' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->success('Profile saved.', $this->presentProfile($this->stories->saveProfile($data, $request->user())));
    }

    /** @return array<string, mixed> */
    private function presentProfile(AkcProfile $profile): array
    {
        $profile->loadMissing('editor:id,name');

        return [...$profile->only(['niche', 'audience', 'tone', 'avoid']), 'updated_at' => $profile->updated_at, 'editor' => $profile->editor?->name];
    }

    /** @return array<string, mixed> */
    private function presentCaption(AkcCaption $caption): array
    {
        $caption->loadMissing(['user:id,name', 'story:id,public_id,number,title']);

        return [
            'id' => $caption->public_id,
            ...$caption->only(['format', 'brief', 'captions']),
            'story' => $caption->story ? ['id' => $caption->story->public_id, 'number' => $caption->story->number, 'title' => $caption->story->title] : null,
            'author' => $caption->user?->name,
            'created_at' => $caption->created_at,
        ];
    }

    /** @return array<string, mixed> */
    private function present(AkcStory $story): array
    {
        $story->loadMissing(['creator:id,name', 'reviewer:id,name']);

        return [
            'id' => $story->public_id,
            ...$story->only(['number', 'format', 'title', 'body', 'caption', 'status', 'review_note']),
            'slides' => $story->slides ?? [],
            'scheduled_on' => $story->scheduled_on?->toDateString(),
            'created_at' => $story->created_at,
            'submitted_at' => $story->submitted_at,
            'reviewed_at' => $story->reviewed_at,
            'posted_at' => $story->posted_at,
            'creator' => $story->creator?->name,
            'reviewer' => Impersonation::actorName($story->reviewer, $story, ['akc_story.approved', 'akc_story.rejected']),
        ];
    }
}
