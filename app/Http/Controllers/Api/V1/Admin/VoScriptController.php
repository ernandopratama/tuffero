<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\VoScriptGenerateRequest;
use App\Http\Requests\Admin\VoScriptUpdateRequest;
use App\Models\AuditLog;
use App\Models\VoScriptGeneration;
use App\Services\Marketing\MarketingModelException;
use App\Services\MarketingGenerator;
use App\Services\VoScriptGenerator;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Generator Skrip VO untuk tim marketing (`marketing_drafts.manage`). */
class VoScriptController extends Controller
{
    use ApiResponse;

    private const HISTORY = 30;

    /** Tiga naskah panjang, kadang diminta ulang sekali: lebih lama dari batas bawaan PHP 30 detik. */
    private const TIME_LIMIT_SECONDS = 300;

    public function index(): JsonResponse
    {
        return $this->success('VO script history retrieved.', [
            'ai_enabled' => MarketingGenerator::enabled(),
            'brands' => collect(VoScriptGeneration::BRANDS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label, 'products' => VoScriptGeneration::productNames($key)])->values(),
            'items' => VoScriptGeneration::with('user:id,name')->orderByDesc('id')->limit(self::HISTORY)->get()->map($this->present(...))->values(),
        ]);
    }

    public function store(VoScriptGenerateRequest $request, VoScriptGenerator $generator): JsonResponse
    {
        set_time_limit(self::TIME_LIMIT_SECONDS);

        try {
            $generation = $generator->generate($request->validated(), $request->user());
        } catch (MarketingModelException $exception) {
            // Pesan sudah aman untuk staf: hanya jenis kegagalan, tanpa isi prompt atau jawaban.
            report($exception);

            return $this->error($exception->getMessage(), [], 503);
        }

        return $this->success('VO script generated.', $this->present($generation->load('user:id,name')), 201);
    }

    /** Simpan hasil suntingan tim: teks naskah dan pilihan yang dipakai. Brief dan fakta asal tidak diubah. */
    public function update(VoScriptUpdateRequest $request, VoScriptGeneration $generation): JsonResponse
    {
        $data = $request->validated();
        $generation->update(['script' => ['versions' => array_values($data['script']['versions']), 'selected' => (int) $data['script']['selected']]]);
        AuditLog::record('vo_script.updated', $generation, ['brand' => $generation->brand], $request->user()->id);

        return $this->success('VO script saved.', $this->present($generation->load('user:id,name')));
    }

    public function destroy(Request $request, VoScriptGeneration $generation): JsonResponse
    {
        AuditLog::record('vo_script.deleted', $generation, ['brand' => $generation->brand], $request->user()->id);
        $generation->delete();

        return $this->success('VO script history deleted.');
    }

    /** @return array<string, mixed> */
    private function present(VoScriptGeneration $generation): array
    {
        return [
            'id' => $generation->public_id,
            ...$generation->only(['brand', 'product', 'duration_seconds', 'brief', 'comment', 'facts', 'script']),
            'author' => $generation->user?->name,
            'created_at' => $generation->created_at,
        ];
    }
}
