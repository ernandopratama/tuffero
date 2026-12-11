<?php

namespace App\Http\Requests\Admin;

use App\Models\VoScriptGeneration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VoScriptGenerateRequest extends FormRequest
{
    /** Izin dijaga di rute (`marketing_drafts.manage`). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $brand = $this->input('brand');
        $products = is_string($brand) && isset(VoScriptGeneration::BRANDS[$brand]) ? VoScriptGeneration::productNames($brand) : [];

        return [
            'brand' => ['required', 'string', Rule::in(array_keys(VoScriptGeneration::BRANDS))],
            'product' => ['nullable', 'string', Rule::in($products)],
            'duration_seconds' => ['required', 'integer', Rule::in(VoScriptGeneration::DURATIONS)],
            'brief' => ['required', 'string', 'min:10', 'max:2000'],
            'comment' => ['nullable', 'string', 'max:500'],
            'facts' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'brand.required' => 'Pilih brand.',
            'brand.in' => 'Brand tidak dikenal.',
            'product.in' => 'Produk tidak ada di brand ini.',
            'duration_seconds.required' => 'Pilih durasi.',
            'duration_seconds.in' => 'Durasi tidak dikenal.',
            'brief.required' => 'Tulis topik atau isi video.',
            'brief.min' => 'Terlalu pendek. Jelaskan topik, masalah, atau momennya.',
            'brief.max' => 'Maksimal 2000 karakter.',
            'comment.max' => 'Maksimal 500 karakter.',
            'facts.max' => 'Maksimal 2000 karakter.',
        ];
    }
}
