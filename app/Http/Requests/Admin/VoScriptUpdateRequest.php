<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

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
        $versions = $this->input('script.versions');
        $last = is_array($versions) ? max(0, count($versions) - 1) : 0;

        return [
            'script' => ['required', 'array:versions,selected'],
            'script.versions' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'script.versions.*' => ['required', 'string', 'max:4000'],
            'script.selected' => ['required', 'integer', 'min:0', "max:{$last}"],
        ];
    }
}
