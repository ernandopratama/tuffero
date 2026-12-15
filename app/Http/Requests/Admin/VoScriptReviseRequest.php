<?php

namespace App\Http\Requests\Admin;

use App\Models\VoScriptRevision;
use Illuminate\Foundation\Http\FormRequest;

/** Revisi naskah terpilih lewat AI: satu arahan singkat (gaya, format, atau penutup baru). */
class VoScriptReviseRequest extends FormRequest
{
    /** Izin dijaga di rute (`marketing_drafts.manage`). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'instruction' => ['required', 'string', 'min:3', 'max:'.VoScriptRevision::MAX_INSTRUCTION],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'instruction.required' => 'Tulis apa yang perlu diubah.',
            'instruction.min' => 'Terlalu pendek.',
            'instruction.max' => 'Maksimal '.VoScriptRevision::MAX_INSTRUCTION.' karakter.',
        ];
    }
}
