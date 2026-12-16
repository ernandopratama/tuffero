<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\VoKnowledgeRequest;
use App\Models\AuditLog;
use App\Models\VoKnowledgeItem;
use App\Models\VoScriptGeneration;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Data pelajaran AI Skrip VO. Melihat: Marketing dan pengelola; mengubah: `vo_knowledge.manage` (Pemilik, Admin Toko, Super
 * Admin). Tidak ada hapus: yang tak dipakai dinonaktifkan. Audit log hanya mencatat brand, jenis, dan nama kolom yang berubah,
 * tanpa isi teks.
 */
class VoKnowledgeController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        return $this->success('VO knowledge retrieved.', [
            'can_manage' => $request->user()->can('vo_knowledge.manage'),
            'brands' => collect(VoScriptGeneration::BRANDS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values(),
            'styles' => collect(VoScriptGeneration::STYLES)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values(),
            'kinds' => collect(VoKnowledgeItem::KINDS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values(),
            'items' => VoKnowledgeItem::with('user:id,name')->orderBy('brand')
                // Gaya bahasa dan daftar kata di atas, contoh naskah di bawah per gaya.
                ->orderByRaw("CASE kind WHEN 'gaya' THEN 0 WHEN 'dipakai' THEN 1 WHEN 'dilarang' THEN 2 ELSE 3 END")->orderBy('style')->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (VoKnowledgeItem $item) => $this->present($item))->values(),
        ]);
    }

    public function store(VoKnowledgeRequest $request): JsonResponse
    {
        $item = (new VoKnowledgeItem)->fill($this->normalize($request->validated()));
        $item->user_id = $request->user()->id;
        $item->save();
        $item->refresh();
        AuditLog::record('vo_knowledge.created', $item, $item->only(['brand', 'kind', 'style']), $request->user()->id);

        return $this->success('VO knowledge created.', $this->present($item->load('user:id,name')), 201);
    }

    public function update(VoKnowledgeRequest $request, VoKnowledgeItem $item): JsonResponse
    {
        $item->fill($this->normalize($request->validated(), $item));
        $fields = array_keys($item->getDirty());
        $item->user_id = $request->user()->id;
        $item->save();
        if ($fields) {
            AuditLog::record('vo_knowledge.updated', $item, ['brand' => $item->brand, 'kind' => $item->kind, 'fields' => $fields], $request->user()->id);
        }

        return $this->success('VO knowledge updated.', $this->present($item->load('user:id,name')));
    }

    /**
     * Gaya hanya untuk contoh naskah.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data, ?VoKnowledgeItem $item = null): array
    {
        if (($data['kind'] ?? $item?->kind) !== VoKnowledgeItem::EXAMPLE) {
            $data['style'] = null;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function present(VoKnowledgeItem $item): array
    {
        return [
            'id' => $item->public_id,
            ...$item->only(['brand', 'kind', 'style', 'title', 'body', 'is_active', 'sort_order']),
            'editor' => $item->user?->name,
            'updated_at' => $item->updated_at,
        ];
    }
}
