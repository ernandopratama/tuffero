<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Pilih naskah yang dipakai, dan (opsional) simpan suntingan langsung naskah itu. */
class VoScriptUpdateRequest extends FormRequest
{
    /** Izin dijaga di rute (`marketing_drafts.manage`). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $versions = $this->route('generation')?->script['versions'] ?? [];
        $last = max(0, count($versions) - 1);

        return [
            'selected' => ['required', 'integer', 'min:0', "max:{$last}"],
            'text' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['text.max' => 'Maksimal 4000 karakter.'];
    }
}
