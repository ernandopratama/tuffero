<?php

namespace App\Http\Requests\Admin;

use App\Models\VoKnowledgeItem;
use App\Models\VoScriptGeneration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Satu data pelajaran AI Skrip VO. Contoh naskah wajib punya gaya; jenis lain tidak memakai gaya. */
class VoKnowledgeRequest extends FormRequest
{
    /** Izin dijaga di rute (`vo_knowledge.manage`). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'brand' => [$required, 'string', Rule::in(array_keys(VoScriptGeneration::BRANDS))],
            'kind' => [$required, 'string', Rule::in(array_keys(VoKnowledgeItem::KINDS))],
            'style' => ['nullable', 'string', Rule::in(array_keys(VoScriptGeneration::STYLES)), Rule::requiredIf(fn () => $this->needsStyle())],
            'title' => [$required, 'string', 'min:3', 'max:120'],
            'body' => [$required, 'string', 'min:3', 'max:'.VoKnowledgeItem::MAX_BODY],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ];
    }

    /** Contoh naskah wajib punya gaya; saat mengubah, gaya lama tetap berlaku bila tidak dikirim. */
    private function needsStyle(): bool
    {
        $item = $this->route('item');
        if ($this->input('kind', $item?->kind) !== VoKnowledgeItem::EXAMPLE) {
            return false;
        }

        return ! $item || $this->has('style') || ! $item->style;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'brand.in' => 'Brand tidak dikenal.',
            'kind.in' => 'Jenis tidak dikenal.',
            'style.required' => 'Contoh naskah wajib punya gaya.',
            'style.in' => 'Gaya tidak dikenal.',
            'title.required' => 'Tulis judul singkat.',
            'body.required' => 'Tulis isinya.',
            'body.max' => 'Maksimal '.VoKnowledgeItem::MAX_BODY.' karakter.',
        ];
    }
}
