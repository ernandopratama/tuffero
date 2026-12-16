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
            'style' => ['required', 'string', Rule::in(array_keys(VoScriptGeneration::STYLES))],
            'prompt' => ['required', 'string', 'min:10', 'max:'.VoScriptGeneration::MAX_PROMPT],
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
            'style.required' => 'Pilih gaya VO.',
            'style.in' => 'Gaya tidak dikenal.',
            'prompt.required' => 'Tulis topik, arahan, dan fakta video.',
            'prompt.min' => 'Terlalu pendek. Jelaskan topik, masalah, atau momennya.',
            'prompt.max' => 'Maksimal '.VoScriptGeneration::MAX_PROMPT.' karakter.',
        ];
    }
}
