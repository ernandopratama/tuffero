<?php

namespace App\Http\Requests\Admin;

use App\Models\MarketingDraft;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MarketingDraftRequest extends FormRequest
{
    /** Izin dijaga di rute (`marketing_drafts.manage`). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // Klaim tren harus membawa sumber dan periode (FR-09).
        $trend = fn () => $this->input('type') === 'trend_report';

        return [
            'type' => ['required', Rule::in(MarketingDraft::CREATABLE_TYPES)],
            'platform' => ['nullable', Rule::in(array_keys(MarketingDraft::PLATFORMS))],
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
            'sources' => [Rule::requiredIf($trend), 'nullable', 'string', 'max:1000'],
            'source_period' => [Rule::requiredIf($trend), 'nullable', 'string', 'max:100'],
            'scheduled_on' => ['nullable', 'date'],
            'duration_seconds' => ['nullable', 'integer', Rule::in(MarketingDraft::DURATIONS)],
            'music_note' => ['nullable', 'string', 'max:300'],
            // Alat dan gaya produksi (D-166): gaya wajib bila alatnya punya daftar gaya, dan harus kosong bila tidak.
            'video_tool' => ['sometimes', Rule::in(array_keys(MarketingDraft::videoTools()))],
            'video_style' => ['nullable', 'string', 'max:40'],
            'with_mascot' => ['sometimes', 'boolean'],
            // D-182: false = video tanpa narasi (teks layar + musik).
            'narration' => ['sometimes', 'boolean'],
            'voice' => ['sometimes', 'nullable', Rule::in(array_keys(config('marketing.voices')))],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function ($validator) {
            if ($validator->errors()->isNotEmpty() || ! $this->has('video_tool')) {
                return;
            }
            $styles = MarketingDraft::videoTools()[$this->input('video_tool')]['styles'];
            $style = $this->input('video_style');
            if ($styles && ! array_key_exists((string) $style, $styles)) {
                $validator->errors()->add('video_style', 'Pilih gaya untuk alat ini.');
            }
            if (! $styles && $style !== null && $style !== '') {
                $validator->errors()->add('video_style', 'Alat ini tidak punya pilihan gaya.');
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'type.in' => 'Jenis tidak dikenal.',
            'platform.in' => 'Platform tidak dikenal.',
            'title.required' => 'Judul wajib diisi.',
            'body.required' => 'Isi wajib diisi.',
            'body.max' => 'Isi maksimal 5000 karakter.',
            'sources.required' => 'Riset tren wajib menyebut sumber.',
            'source_period.required' => 'Riset tren wajib menyebut periode.',
            'duration_seconds.in' => 'Durasi hanya 15, 30, atau 60 detik.',
            'music_note.max' => 'Catatan musik maksimal 300 karakter.',
            'video_tool.in' => 'Alat video tidak dikenal.',
            'voice.in' => 'Suara narasi tidak dikenal.',
        ];
    }
}
