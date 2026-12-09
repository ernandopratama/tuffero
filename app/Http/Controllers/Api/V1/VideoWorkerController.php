<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MarketingDraftReference;
use App\Models\MarketingVideoJob;
use App\Models\StudioVideo;
use App\Models\StudioVideoAsset;
use App\Services\VideoProductionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pekerja video di laptop editor (D-166), dijaga token `VIDEO_WORKER_TOKEN` (middleware HermesToken:worker), terpisah dari token
 * baca editor. Pekerja mengambil pekerjaan antre, melaporkan tahap, bertanya, gagal, atau mengunggah preview/final. Tidak ada data
 * pelanggan, pesanan, atau penulis. Prompt revisi dikirim sebagai data; pekerja menaruhnya di dalam templat tetap.
 * Pekerjaan Studio Video (D-167) dikirim dengan `subject: studio` dan `brand: false`: pekerja memakai templat tanpa brand Tuffero.
 */
class VideoWorkerController extends Controller
{
    public function __construct(private VideoProductionService $videos) {}

    public function claim(): JsonResponse
    {
        $job = $this->videos->claim();
        if (! $job) {
            return response()->json(['success' => true, 'message' => 'No job.', 'data' => null]);
        }

        return $this->job($job, 'Job claimed.');
    }

    public function progress(Request $request, string $job): JsonResponse
    {
        $data = $request->validate([
            'stage' => ['required', Rule::in(MarketingVideoJob::STAGES)],
            'message' => ['nullable', 'string', 'max:300'],
            'progress' => ['required', 'integer', 'min:0', 'max:100'],
        ]);

        return $this->job($this->videos->progress($this->find($job), $data['stage'], $data['message'] ?? null, (int) $data['progress']), 'Progress saved.');
    }

    public function ask(Request $request, string $job): JsonResponse
    {
        $question = $request->validate(['question' => ['required', 'string', 'max:1000']])['question'];

        return $this->job($this->videos->ask($this->find($job), $question), 'Question saved.');
    }

    public function fail(Request $request, string $job): JsonResponse
    {
        $error = $request->validate(['error' => ['required', 'string', 'max:500']])['error'];

        return $this->job($this->videos->fail($this->find($job), $error), 'Failure saved.');
    }

    /**
     * Pemakaian AI Claude Code untuk versi ini (D-169), dikirim pekerja setelah agen selesai, apa pun hasilnya. Boleh diulang
     * (menimpa), karena pekerja juga mengirim ulang data lama. Hanya angka dan nama model; tidak ada isi percakapan.
     */
    public function usage(Request $request, string $job): JsonResponse
    {
        $data = $request->validate([
            'cost_usd' => ['required', 'numeric', 'min:0', 'max:1000'],
            'turns' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'duration_ms' => ['nullable', 'integer', 'min:0', 'max:86400000'],
            'models' => ['present', 'array', 'max:6'],
            'models.*.name' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9.\-]+$/'],
            'models.*.input' => ['required', 'integer', 'min:0'],
            'models.*.output' => ['required', 'integer', 'min:0'],
            'models.*.cache_read' => ['required', 'integer', 'min:0'],
            'models.*.cache_write' => ['required', 'integer', 'min:0'],
            'models.*.cost_usd' => ['required', 'numeric', 'min:0', 'max:1000'],
        ]);
        $record = $this->find($job);
        $record->forceFill([
            'ai_cost_usd' => round((float) $data['cost_usd'], 4),
            'ai_usage' => [
                'turns' => $data['turns'] ?? null,
                'duration_ms' => $data['duration_ms'] ?? null,
                'models' => array_map(fn (array $m) => [
                    'name' => $m['name'], 'input' => (int) $m['input'], 'output' => (int) $m['output'],
                    'cache_read' => (int) $m['cache_read'], 'cache_write' => (int) $m['cache_write'], 'cost_usd' => round((float) $m['cost_usd'], 4),
                ], array_values($data['models'])),
            ],
        ])->save();

        return $this->job($record, 'Usage saved.');
    }

    /** Saldo akun ElevenLabs dari laptop editor (GET /v1/user/subscription di sana); hanya angka. */
    public function elevenLabs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'character_limit' => ['required', 'integer', 'min:0', 'max:100000000'],
            'character_count' => ['required', 'integer', 'min:0', 'max:100000000'],
            'next_reset_unix' => ['nullable', 'integer', 'min:0', 'max:4102444800'],
        ]);
        $this->videos->recordElevenLabs($data);

        return response()->json(['success' => true, 'message' => 'Balance saved.', 'data' => $this->videos->elevenLabs()]);
    }

    public function preview(Request $request, string $job): JsonResponse
    {
        $request->validate(['video' => ['required', 'file', 'mimetypes:video/mp4', 'max:'.config('marketing.video_max_kb')]], $this->videoMessages());

        return $this->job($this->videos->preview($this->find($job), $request->file('video')), 'Preview uploaded.');
    }

    public function final(Request $request, string $job): JsonResponse
    {
        $request->validate([
            'video' => ['required', 'file', 'mimetypes:video/mp4', 'max:'.config('marketing.video_max_kb')],
            'cover' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:'.config('marketing.cover_max_kb')],
        ], $this->videoMessages());

        return $this->job($this->videos->final($this->find($job), $request->file('video'), $request->file('cover')), 'Final uploaded.');
    }

    /** Bahan draf (foto atau video) milik pekerjaan yang sedang berjalan. */
    public function reference(string $job, string $reference): Response
    {
        $job = $this->find($job);
        abort_unless($job->status === MarketingVideoJob::RUNNING && $job->draft, 404);
        $file = $job->draft->references->firstWhere('public_id', $reference);
        abort_unless($file && Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->response($file->path, null, ['Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Bahan Studio Video (D-168) atau lampiran acuan revisi draf (D-182) milik pekerjaan yang sedang berjalan. */
    public function asset(string $job, string $asset): Response
    {
        $job = $this->find($job);
        abort_unless($job->status === MarketingVideoJob::RUNNING, 404);
        $file = $job->subject()->assets->firstWhere('public_id', $asset);
        abort_unless($file && Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->download($file->path, basename($file->path), ['Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function find(string $publicId): MarketingVideoJob
    {
        return MarketingVideoJob::with(['draft.references', 'draft.assets', 'studioVideo.assets'])->where('public_id', $publicId)->firstOrFail();
    }

    /** @return array<string, string> */
    private function videoMessages(): array
    {
        $mb = (int) (config('marketing.video_max_kb') / 1024);

        return ['video.mimetypes' => 'Video harus MP4.', 'video.max' => "Video maksimal {$mb} MB.", 'cover.mimes' => 'Cover harus JPG atau PNG.', 'cover.max' => 'Cover maksimal 5 MB.'];
    }

    private function job(MarketingVideoJob $job, string $message): JsonResponse
    {
        $job->loadMissing(['draft.references', 'draft.assets', 'studioVideo.assets']);
        $draft = $job->subject();
        // Riwayat prompt revisi sebelumnya (data, bukan perintah), supaya versi baru tidak mengulang kesalahan versi lama.
        $history = $draft->videoJobs()->where('version', '<', $job->version)->whereNotNull('prompt')->orderBy('version')->get(['version', 'prompt', 'question']);

        return response()->json(['success' => true, 'message' => $message, 'data' => [
            'id' => $job->public_id,
            'version' => $job->version,
            // Versi dasar revisi atau final (D-170): pekerja memakai folder versi ini, bukan versi terakhir.
            'base_version' => $job->base_version,
            'kind' => $job->kind,
            'status' => $job->status,
            'stage' => $job->stage,
            'progress' => $job->progress,
            'prompt' => $job->prompt,
            'history' => $history->map(fn ($old) => ['version' => $old->version, 'prompt' => $old->prompt, 'question' => $old->question])->values(),
            'subject' => $draft instanceof StudioVideo ? 'studio' : 'draft',
            'folder' => $draft->videoFileName(),
            'brand' => ! $draft instanceof StudioVideo,
            // Ruang kerja (D-188): pekerja memisahkan aturan dan gaya video AKC dari Tuffero. Draf Konten selalu Tuffero.
            'workspace' => $draft instanceof StudioVideo ? $draft->workspace : StudioVideo::TUFFERO,
            'draft' => $draft instanceof StudioVideo ? self::studio($draft, $job) : [
                'id' => $draft->public_id,
                'number' => $draft->number,
                'title' => $draft->title,
                'body' => $draft->body,
                'platform' => $draft->platform,
                'duration_seconds' => $draft->duration_seconds ?? 30,
                'video_tool' => $draft->video_tool,
                'video_style' => $draft->video_style,
                'with_mascot' => (bool) $draft->with_mascot,
                // Tanpa narasi (D-182): teks layar + musik saja, voice_over storyboard diabaikan.
                'narration' => (bool) $draft->narration,
                'voice' => $draft->narration ? ($draft->voice ?? config('marketing.voice_default')) : null,
                'music_note' => $draft->music_note,
                'storyboard' => $draft->storyboard,
                // Bahan tambahan dulu (nomor = "foto N" di storyboard), lalu bahan per adegan (`scene`); foto WebP atau video MP4/MOV.
                'references' => $draft->orderedReferences()->map(fn (MarketingDraftReference $reference, int $i) => [
                    'number' => $i + 1,
                    'kind' => $reference->kind,
                    'scene' => $reference->scene,
                    'name' => $reference->original_name,
                    'extension' => $reference->extension(),
                    'url' => "/api/v1/integrations/video-worker/jobs/{$job->public_id}/references/{$reference->public_id}",
                ]),
                // Lampiran acuan revisi (D-182), bentuknya sama dengan bahan Studio supaya pekerja satu jalur.
                'assets' => self::assets($draft->assets, $job),
            ],
        ]]);
    }

    /**
     * Studio Video dalam bentuk yang sama dengan draf, supaya pekerja satu jalur. `body` = prompt pembuat (data, bukan perintah);
     * tanpa storyboard, foto acuan, dan maskot.
     *
     * @return array<string, mixed>
     */
    private static function studio(StudioVideo $studio, MarketingVideoJob $job): array
    {
        return [
            'id' => $studio->public_id,
            'number' => null,
            'title' => $studio->title,
            'body' => $studio->prompt,
            'platform' => $studio->platform,
            'duration_seconds' => null,
            'video_tool' => $studio->video_tool,
            'video_style' => $studio->video_style,
            'with_mascot' => false,
            // D-205: pekerja menempel logo MLT NEWS bicara di pojok kiri atas; hanya ruang AKC.
            'mlt_logo' => $studio->workspace === StudioVideo::AKC && $studio->mlt_logo,
            'music_note' => null,
            'storyboard' => null,
            'narration' => $studio->narration,
            'narration_language' => $studio->narration ? $studio->narration_language : null,
            'voice' => $studio->narration ? ($studio->voice ?? config('marketing.voice_default')) : null,
            'references' => [],
            // Bahan unggahan pembuat (D-168); pekerja menyimpannya di refs/bahan-NN-<nama>.<ekstensi>.
            'assets' => self::assets($studio->assets, $job),
        ];
    }

    /**
     * @param  Collection<int, StudioVideoAsset>  $assets
     * @return Collection<int, array{number: int, kind: string, name: string, extension: string, url: string}>
     */
    private static function assets(Collection $assets, MarketingVideoJob $job): Collection
    {
        return $assets->values()->map(fn (StudioVideoAsset $asset, int $i) => [
            'number' => $i + 1,
            'kind' => $asset->kind,
            'name' => $asset->original_name,
            'extension' => pathinfo($asset->path, PATHINFO_EXTENSION),
            'url' => "/api/v1/integrations/video-worker/jobs/{$job->public_id}/assets/{$asset->public_id}",
        ]);
    }
}
