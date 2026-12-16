<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\VoScriptGenerateRequest;
use App\Http\Requests\Admin\VoScriptReviseRequest;
use App\Http\Requests\Admin\VoScriptUpdateRequest;
use App\Models\AuditLog;
use App\Models\VoScriptGeneration;
use App\Models\VoScriptRevision;
use App\Services\Marketing\MarketingModelException;
use App\Services\MarketingGenerator;
use App\Services\VoScriptGenerator;
use App\Traits\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Generator Skrip VO untuk tim marketing (`marketing_drafts.manage`). Riwayat terbuka untuk seluruh tim yang punya izin.
 * Pembuatan dan revisi AI masuk antrean: balasan 202 dengan status, halaman memantau lewat `show`.
 */
class VoScriptController extends Controller
{
    use ApiResponse;

    private const HISTORY = 30;

    public function index(): JsonResponse
    {
        return $this->success('VO script history retrieved.', [
            'ai_enabled' => MarketingGenerator::enabled(),
            'styles' => collect(VoScriptGeneration::STYLES)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values(),
            'brands' => collect(VoScriptGeneration::BRANDS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label, 'products' => VoScriptGeneration::productNames($key)])->values(),
            'items' => VoScriptGeneration::with('user:id,name')->withExists('revisions')->orderByDesc('id')->limit(self::HISTORY)->get()->map(fn (VoScriptGeneration $generation) => $this->present($generation))->values(),
        ]);
    }

    /** Satu naskah dengan riwayat revisinya; dipakai juga untuk memantau status antrean. */
    public function show(VoScriptGeneration $generation): JsonResponse
    {
        return $this->success('VO script retrieved.', $this->present($generation->load('user:id,name'), true));
    }

    public function store(VoScriptGenerateRequest $request, VoScriptGenerator $generator): JsonResponse
    {
        return $this->attempt(fn () => $generator->queue($request->validated(), $request->user()), 'VO script queued.');
    }

    public function retry(Request $request, VoScriptGeneration $generation, VoScriptGenerator $generator): JsonResponse
    {
        return $this->attempt(function () use ($generator, $generation, $request) {
            $generator->retry($generation, $request->user());

            return $generation;
        }, 'VO script queued again.');
    }

    public function revise(VoScriptReviseRequest $request, VoScriptGeneration $generation, VoScriptGenerator $generator): JsonResponse
    {
        return $this->attempt(function () use ($generator, $generation, $request) {
            $generator->requestRevision($generation, $request->validated(), $request->user());

            return $generation;
        }, 'VO script revision queued.');
    }

    public function retryRevision(Request $request, VoScriptGeneration $generation, int $revision, VoScriptGenerator $generator): JsonResponse
    {
        $row = $generation->revisions()->findOrFail($revision);

        return $this->attempt(function () use ($generator, $generation, $row, $request) {
            $generator->retryRevision($row, $request->user());

            return $generation;
        }, 'VO script revision queued again.');
    }

    /** Pilih naskah dan simpan suntingan langsung naskah terpilih (dicatat di riwayat revisi). Prompt asal tidak diubah. */
    public function update(VoScriptUpdateRequest $request, VoScriptGeneration $generation, VoScriptGenerator $generator): JsonResponse
    {
        $data = $request->validated();

        return $this->attempt(function () use ($generator, $generation, $data, $request) {
            $generator->select($generation, (int) $data['selected'], $data['text'] ?? null, $request->user());

            return $generation;
        }, 'VO script saved.', 200);
    }

    /** Kembalikan naskah ke teks asli AI (`revision` kosong) atau ke teks salah satu revisinya. */
    public function restore(Request $request, VoScriptGeneration $generation, VoScriptGenerator $generator): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:0', 'max:2'], 'revision' => ['nullable', 'integer']]);
        $revision = isset($data['revision']) ? $generation->revisions()->findOrFail($data['revision']) : null;

        return $this->attempt(function () use ($generator, $generation, $data, $revision, $request) {
            $generator->restore($generation, (int) $data['version'], $revision, $request->user());

            return $generation;
        }, 'VO script restored.', 200);
    }

    public function destroy(Request $request, VoScriptGeneration $generation): JsonResponse
    {
        AuditLog::record('vo_script.deleted', $generation, ['brand' => $generation->brand], $request->user()->id);
        $generation->delete();

        return $this->success('VO script history deleted.');
    }

    /** @param Closure(): VoScriptGeneration $action */
    private function attempt(Closure $action, string $message, int $status = 202): JsonResponse
    {
        try {
            $generation = $action();
        } catch (MarketingModelException $exception) {
            // Pesan sudah aman untuk staf: hanya jenis kegagalan, tanpa isi prompt atau jawaban.
            $code = in_array($exception->getCode(), [409, 422], true) ? $exception->getCode() : 503;

            return $this->error($exception->getMessage(), [], $code);
        }

        return $this->success($message, $this->present($generation->refresh()->load('user:id,name'), true), $status);
    }

    /**
     * @param  array<string, mixed>  $script
     * @return array<string, mixed>
     */
    private function plainScript(array $script): array
    {
        foreach (['versions', 'originals'] as $key) {
            if (is_array($script[$key] ?? null)) {
                $script[$key] = array_map(fn ($text) => is_string($text) ? VoScriptGenerator::plain($text) : $text, $script[$key]);
            }
        }

        return $script;
    }

    /** @return array<string, mixed> */
    private function present(VoScriptGeneration $generation, bool $withRevisions = false): array
    {
        $stale = VoScriptGeneration::isStale($generation->status, $generation->updated_at);

        return [
            'id' => $generation->public_id,
            ...$generation->only(['brand', 'product', 'duration_seconds', 'style']),
            // Tanda bantu baca lama (sebelum 15 Des 2026) tidak ditampilkan dan tidak ikut tersalin.
            'script' => is_array($generation->script) ? $this->plainScript($generation->script) : null,
            // Setelah ada revisi, hanya naskah terpilih yang ditampilkan; naskah lain tetap tersimpan.
            'locked' => (bool) ($generation->revisions_exists ?? $generation->revisions()->exists()),
            'prompt' => $generation->promptText(),
            'status' => $stale ? VoScriptGeneration::FAILED : $generation->status,
            'error' => $stale ? 'Terlalu lama tanpa kabar. Coba lagi.' : $generation->error,
            'author' => $generation->user?->name,
            'created_at' => $generation->created_at,
            'finished_at' => $generation->finished_at,
            ...($withRevisions ? ['revisions' => $generation->revisions()->with('user:id,name')->orderByDesc('id')->limit(50)->get()->map(function (VoScriptRevision $revision) {
                $stale = VoScriptGeneration::isStale($revision->status, $revision->updated_at);

                return [
                    ...$revision->only(['id', 'version', 'kind', 'style', 'instruction']),
                    'text' => $revision->text === null ? null : VoScriptGenerator::plain($revision->text),
                    'status' => $stale ? VoScriptGeneration::FAILED : $revision->status,
                    'error' => $stale ? 'Terlalu lama tanpa kabar. Coba lagi.' : $revision->error,
                    'author' => $revision->user?->name,
                    'created_at' => $revision->created_at,
                ];
            })->values()] : []),
        ];
    }
}
