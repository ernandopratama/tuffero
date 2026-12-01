<?php

namespace App\Http\Requests\Admin;

use App\Models\AkcStory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AkcStoryRequest extends FormRequest
{
    /** Izin dijaga di rute (`akc.manage`). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'format' => ['required', Rule::in(array_keys(AkcStory::FORMATS))],
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:10000'],
            'slides' => ['nullable', 'array', 'max:'.AkcStory::MAX_SLIDES],
            'slides.*' => ['nullable', 'string', 'max:1000'],
            'caption' => ['nullable', 'string', 'max:'.AkcStory::MAX_CAPTION],
            'scheduled_on' => ['nullable', 'date'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'title.required' => 'Tulis judul cerita.',
            'body.required' => 'Tulis naskah cerita.',
            'slides.max' => 'Carousel maksimal '.AkcStory::MAX_SLIDES.' slide.',
            'caption.max' => 'Caption maksimal '.AkcStory::MAX_CAPTION.' karakter (batas Instagram).',
        ];
    }
}
