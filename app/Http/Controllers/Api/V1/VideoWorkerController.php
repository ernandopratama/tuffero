<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MarketingDraft;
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
 * Video brand Studio (D-210) dikirim dengan `brand: true` dan `draft.brand_key`: pekerja memakai templat `studio-brand.md`.
 * Rekaman staf (D-211) dan Veo (D-219) membawa `staff_storyboard`: tahap `buat` (kirim storyboard lalu berhenti) atau `pakai` (render yang disetujui).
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

    /**
     * Storyboard Rekaman staf (D-211) dan Veo (D-219): `storyboard` (JSON) + `frames[]` (JPG/PNG, bingkai ke-i untuk adegan ke-i). Isi teks
     * dibatasi panjang dan jenisnya; gerak, transisi, musik, dan efek hanya nilai yang dikenal editor. `prompt` = prompt klip AI Veo
     * (bahasa Inggris) yang dipakai persis setelah storyboard disetujui.
     */
    public function storyboard(Request $request, string $job): JsonResponse
    {
        $request->validate([
            'storyboard' => ['required', 'string', 'max:60000', 'json'],
            'frames' => ['nullable', 'array', 'max:40'],
            'frames.*' => ['file', 'mimes:jpg,jpeg,png', 'max:2048'],
        ]);
        $storyboard = validator(json_decode($request->input('storyboard'), true) ?? [], [
            'musik' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9_-]+(\/[a-z0-9_-]+)*$/'],
            'musik_mulai' => ['nullable', 'numeric', 'min:0', 'max:600'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'adegan' => ['required', 'array', 'min:1', 'max:40'],
            'adegan.*.teks' => ['required', 'string', 'max:600'],
            'adegan.*.bahan' => ['required', 'string', 'max:200'],
            'adegan.*.mulai_klip' => ['nullable', 'numeric', 'min:0', 'max:3600'],
            'adegan.*.detik' => ['nullable', 'numeric', 'min:0', 'max:120'],
            'adegan.*.teks_layar' => ['nullable', 'string', 'max:80'],
            'adegan.*.gerak' => ['nullable', Rule::in(self::GERAK)],
            'adegan.*.transisi' => ['nullable', Rule::in(self::TRANSISI)],
            'adegan.*.efek' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9_-]+(\/[a-z0-9_-]+)*$/'],
            ...self::audioRules(),
            'adegan.*.alasan' => ['nullable', 'string', 'max:300'],
            'adegan.*.prompt' => ['nullable', 'string', 'max:1500'],
            // Video panduan: screenshot bahan yang tampil di bingkai HP (tanpa zoom), dan titik ketuknya (pecahan lebar, tinggi).
            'adegan.*.layar' => ['nullable', 'string', 'max:200'],
            'adegan.*.fokus' => ['nullable', 'array', 'size:2'],
            'adegan.*.fokus.*' => ['numeric', 'between:0,1'],
            // Kotak merah penanda bagian yang dibahas: [x, y, lebar, tinggi], pecahan screenshot.
            'adegan.*.kotak' => ['nullable', 'array', 'size:4'],
            'adegan.*.kotak.*' => ['numeric', 'between:0,1'],
        ])->validate();
        $frames = array_values($request->file('frames') ?? []);

        return $this->job($this->videos->storyboard($this->find($job), self::storyboardFields($storyboard), $frames), 'Storyboard saved.');
    }

    /** Gerak kamera buatan dan transisi yang dikenal editor Remotion (D-211). */
    public const GERAK = ['diam', 'punch-in', 'zoom-in', 'zoom-out'];

    public const TRANSISI = ['potong', 'crossfade'];

    /** Suara latar per adegan (18 Des 2026): kunci berkas `pustaka-audio/suasana/` di pekerja, tanpa ekstensi. */
    public const SUASANA = [
        'ruang/es-room_tone-quiet', 'ruang/es-fridge-hum', 'ruang/es-cafe-busy', 'ruang/es-city-street', 'ruang/es-city-distant',
        'cuaca/es-rain-window', 'cuaca/es-rain-roof', 'cuaca/es-rain-tin_roof', 'cuaca/es-rain-street', 'cuaca/es-wind-trees', 'cuaca/es-wind-open',
        'alam/es-night-crickets', 'alam/es-forest-morning', 'alam/es-stream-brook',
    ];

    /** Dinamika musik per adegan: naik (klimaks/ajakan), turun (bagian tenang), jeda (musik hampir diam 0,6 dtk di awal adegan). */
    public const DINAMIKA = ['naik', 'turun', 'jeda'];

    /**
     * Aturan suasana dan dinamika musik per adegan; dipakai juga saat pembuat video mengubahnya di dashboard.
     *
     * @return array<string, mixed>
     */
    public static function audioRules(): array
    {
        return [
            'adegan.*.suasana' => ['nullable', Rule::in(self::SUASANA)],
            'adegan.*.musik' => ['nullable', Rule::in(self::DINAMIKA)],
        ];
    }

    /**
     * Hanya kolom yang dikenal, supaya JSON dari pekerja tidak membawa kunci lain ke database.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function storyboardFields(array $data): array
    {
        $keys = ['teks', 'bahan', 'mulai_klip', 'detik', 'teks_layar', 'gerak', 'transisi', 'efek', 'suasana', 'musik', 'alasan', 'prompt', 'layar', 'fokus', 'kotak'];

        return [
            'musik' => $data['musik'] ?? null,
            'musik_mulai' => $data['musik_mulai'] ?? null,
            'catatan' => $data['catatan'] ?? null,
            'adegan' => array_map(fn (array $scene) => array_intersect_key($scene, array_flip($keys)), array_values($data['adegan'])),
        ];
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
        // D-210: Studio Video dari draf memakai bahan per adegan draf asalnya.
        $draft = $job->draft ?? $job->studioVideo?->sourceDraft;
        abort_unless($job->status === MarketingVideoJob::RUNNING && $draft, 404);
        $file = $draft->references->firstWhere('public_id', $reference);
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
        return MarketingVideoJob::with(['draft.references', 'draft.assets', 'studioVideo.assets', 'studioVideo.sourceDraft.references'])->where('public_id', $publicId)->firstOrFail();
    }

    /** @return array<string, string> */
    private function videoMessages(): array
    {
        $mb = (int) (config('marketing.video_max_kb') / 1024);

        return ['video.mimetypes' => 'Video harus MP4.', 'video.max' => "Video maksimal {$mb} MB.", 'cover.mimes' => 'Cover harus JPG atau PNG.', 'cover.max' => 'Cover maksimal 5 MB.'];
    }

    private function job(MarketingVideoJob $job, string $message): JsonResponse
    {
        $job->loadMissing(['draft.references', 'draft.assets', 'studioVideo.assets', 'studioVideo.sourceDraft.references']);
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
            // Aturan brand Tuffero: draf Konten dan video brand Studio (D-210); video bebas tanpa brand.
            'brand' => ! $draft instanceof StudioVideo || $draft->brand !== null,
            // Ruang kerja (D-188): pekerja memisahkan aturan dan gaya video AKC dari Tuffero. Draf Konten selalu Tuffero.
            'workspace' => $draft instanceof StudioVideo ? $draft->workspace : StudioVideo::TUFFERO,
            // D-211/D-219: tahap storyboard Rekaman staf dan Veo, dan storyboard terakhir (yang disetujui untuk `pakai`, yang direvisi untuk `buat`).
            'staff_storyboard' => self::staffStoryboard($job, $draft),
            'draft' => $draft instanceof StudioVideo ? self::studio($draft, $job) : [
                'id' => $draft->public_id,
                'number' => $draft->number,
                'title' => $draft->title,
                'body' => $draft->body,
                'platform' => $draft->platform,
                'duration_seconds' => $draft->duration_seconds ?? 30,
                'aspect_ratio' => '9:16',
                'video_tool' => $draft->video_tool,
                'video_style' => $draft->video_style,
                'with_mascot' => (bool) $draft->with_mascot,
                // Tanpa narasi (D-182): teks layar + musik saja, voice_over storyboard diabaikan.
                'narration' => (bool) $draft->narration,
                'voice' => $draft->narration ? ($draft->voice ?? config('marketing.voice_default')) : null,
                'music_note' => $draft->music_note,
                'storyboard' => $draft->storyboard,
                // Bahan tambahan dulu (nomor = "foto N" di storyboard), lalu bahan per adegan (`scene`); foto WebP atau video MP4/MOV.
                'references' => self::references($draft, $job),
                // Lampiran acuan revisi (D-182), bentuknya sama dengan bahan Studio supaya pekerja satu jalur.
                'assets' => self::assets($draft->assets, $job),
            ],
        ]]);
    }

    /** @return array{phase: string|null, storyboard: array<string, mixed>|null, approved: bool}|null */
    private static function staffStoryboard(MarketingVideoJob $job, MarketingDraft|StudioVideo $draft): ?array
    {
        if (! $draft instanceof StudioVideo || ! in_array($draft->video_tool, VideoProductionService::STORYBOARD_TOOLS, true)) {
            return null;
        }
        $last = $job->storyboard ? $job : $draft->videoJobs()->where('version', '<', $job->version)->where('status', '!=', MarketingVideoJob::CANCELLED)
            ->whereNotNull('storyboard')->reorder('version', 'desc')->first();
        $storyboard = $last?->storyboard;
        if ($storyboard) {
            // Path bingkai di server tidak berguna bagi pekerja.
            $storyboard['adegan'] = array_map(fn (array $scene) => array_diff_key($scene, ['bingkai' => true]), $storyboard['adegan'] ?? []);
        }

        return ['phase' => VideoProductionService::storyboardPhase($job), 'storyboard' => $storyboard, 'approved' => (bool) $last?->storyboard_approved_at];
    }

    /**
     * Studio Video dalam bentuk yang sama dengan draf, supaya pekerja satu jalur. `body` = prompt pembuat (data, bukan perintah);
     * tanpa storyboard, foto acuan, dan maskot.
     *
     * @return array<string, mixed>
     */
    private static function studio(StudioVideo $studio, MarketingVideoJob $job): array
    {
        $source = $studio->sourceDraft;

        return [
            'id' => $studio->public_id,
            'number' => null,
            'title' => $studio->title,
            'body' => $studio->prompt,
            'platform' => $studio->platform,
            'duration_seconds' => $source?->duration_seconds,
            // D-210: brand (tuffero/king-abdi) atau null untuk video bebas; format 9:16 atau 1:1.
            'brand_key' => $studio->brand,
            'aspect_ratio' => $studio->aspect_ratio,
            'video_tool' => $studio->video_tool,
            'video_style' => $studio->video_style,
            'with_mascot' => false,
            // D-205: pekerja menempel logo MLT NEWS bicara di pojok kiri atas; hanya ruang AKC.
            'mlt_logo' => $studio->workspace === StudioVideo::AKC && $studio->mlt_logo,
            'music_note' => $source?->music_note,
            // Audio pilihan tim (18 Des 2026, Rekaman staf dan Veo): diisikan ke storyboard bila pekerja tidak mengisinya.
            'musik_mulai' => $studio->musik_mulai,
            'suasana' => $studio->suasana,
            // Storyboard draf asal (pintu dari Draf Konten), bila sudah siap.
            'storyboard' => $source && $source->storyboard_status === MarketingDraft::STORYBOARD_READY ? $source->storyboard : null,
            'narration' => $studio->narration,
            'narration_language' => $studio->narration ? $studio->narration_language : null,
            'voice' => $studio->narration ? ($studio->voice ?? config('marketing.voice_default')) : null,
            // Teks narasi persis dari tim (D-210): pekerja membacakannya, atau memakainya untuk subtitle suara VO unggahan (bahan `audio`).
            'narration_text' => $studio->narration ? $studio->narration_text : null,
            'references' => $source ? self::references($source, $job) : [],
            // Bahan unggahan pembuat (D-168); pekerja menyimpannya di refs/bahan-NN-<nama>.<ekstensi>.
            'assets' => self::assets($studio->assets, $job),
        ];
    }

    /** @return Collection<int, array{number: int, kind: string, scene: int|null, name: string|null, extension: string, url: string}> */
    private static function references(MarketingDraft $draft, MarketingVideoJob $job): Collection
    {
        return $draft->orderedReferences()->map(fn (MarketingDraftReference $reference, int $i) => [
            'number' => $i + 1,
            'kind' => $reference->kind,
            'scene' => $reference->scene,
            'name' => $reference->original_name,
            'extension' => $reference->extension(),
            'url' => "/api/v1/integrations/video-worker/jobs/{$job->public_id}/references/{$reference->public_id}",
        ]);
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
