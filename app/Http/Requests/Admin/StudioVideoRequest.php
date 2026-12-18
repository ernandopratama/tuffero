<?php

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Api\V1\VideoWorkerController;
use App\Models\MarketingDraft;
use App\Models\StudioVideo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Isian Studio Video (D-167, D-210). Izin dan aturan brand per akun dijaga controller dan StudioVideoPolicy. */
class StudioVideoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $max = (int) config('marketing.studio_prompt_max');

        return [
            'title' => ['required', 'string', 'max:150'],
            'prompt' => ['required', 'string', 'min:10', "max:{$max}"],
            'video_tool' => ['required', Rule::in(array_keys(StudioVideo::tools()))],
            'video_style' => ['nullable', 'string', 'max:40'],
            'narration' => ['required', 'boolean'],
            'voice' => ['nullable', Rule::in(array_keys(config('marketing.voices')))],
            'narration_language' => ['required_if:narration,true', 'nullable', Rule::in(array_keys(config('marketing.studio_languages')))],
            // D-205: logo MLT NEWS di pojok kiri atas; hanya dipakai video ruang AKC, bawaan menyala.
            'mlt_logo' => ['sometimes', 'boolean'],
            'platform' => ['required', Rule::in(array_keys(MarketingDraft::PLATFORMS))],
            // D-210: brand video tim (wajib untuk Marketing, diperiksa controller), format, dan teks narasi persis dari tim.
            'brand' => ['nullable', Rule::in(array_keys(StudioVideo::BRANDS))],
            'aspect_ratio' => ['sometimes', Rule::in(array_keys(StudioVideo::ASPECT_RATIOS))],
            'narration_text' => ['nullable', 'string', 'max:'.StudioVideo::NARRATION_TEXT_MAX],
            // Audio Rekaman staf dan Veo (18 Des 2026): detik mulai lagu dan suasana bawaan semua adegan.
            'musik_mulai' => ['nullable', 'numeric', 'min:0', 'max:600'],
            'suasana' => ['nullable', Rule::in(VideoWorkerController::SUASANA)],
            // D-188: ruang kerja saat membuat video; izinnya diperiksa controller. Diabaikan saat mengubah isian.
            'workspace' => ['nullable', Rule::in(array_keys(StudioVideo::WORKSPACES))],
        ];
    }

    /** Gaya wajib bila alatnya punya daftar gaya, dan harus kosong bila tidak. */
    public function after(): array
    {
        return [function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $styles = StudioVideo::tools()[$this->input('video_tool')]['styles'];
            $style = $this->input('video_style');
            if ($styles && ! array_key_exists((string) $style, $styles)) {
                $validator->errors()->add('video_style', 'Pilih gaya untuk alat ini.');
            }
            if (! $styles && $style !== null && $style !== '') {
                $validator->errors()->add('video_style', 'Alat ini tidak punya pilihan gaya.');
            }
        }];
    }

    /** Bentuk siap simpan: gaya kosong jadi null, bahasa default Indonesia bila tanpa narasi. */
    public function studio(): array
    {
        $data = $this->validated();
        $data['video_style'] = ($data['video_style'] ?? '') === '' ? null : $data['video_style'];
        $data['narration_language'] = $data['narration_language'] ?? 'id';
        $data['voice'] = $data['narration'] ? ($data['voice'] ?? null) : null;
        $data['narration_text'] = $data['narration'] && trim((string) ($data['narration_text'] ?? '')) !== '' ? trim($data['narration_text']) : null;
        $data['brand'] ??= null;
        $audio = in_array($data['video_tool'], StudioVideo::AUDIO_TOOLS, true);
        $data['musik_mulai'] = $audio && isset($data['musik_mulai']) ? +$data['musik_mulai'] : null;
        $data['suasana'] = $audio ? ($data['suasana'] ?? null) : null;
        unset($data['workspace']);

        return $data;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $max = (int) config('marketing.studio_prompt_max');

        return [
            'title.required' => 'Judul wajib diisi.',
            'title.max' => 'Judul maksimal 150 karakter.',
            'prompt.required' => 'Tulis prompt videonya.',
            'prompt.min' => 'Prompt terlalu pendek. Jelaskan isi videonya.',
            'prompt.max' => "Prompt maksimal {$max} karakter.",
            'video_tool.required' => 'Pilih alat video.',
            'video_tool.in' => 'Alat video tidak dikenal.',
            'narration_language.required_if' => 'Pilih bahasa narasi.',
            'narration_language.in' => 'Bahasa narasi tidak dikenal.',
            'voice.in' => 'Suara narasi tidak dikenal.',
            'platform.in' => 'Platform tidak dikenal.',
            'brand.in' => 'Brand tidak dikenal.',
            'aspect_ratio.in' => 'Format video tidak dikenal.',
            'musik_mulai.numeric' => 'Detik mulai lagu harus angka.',
            'musik_mulai.min' => 'Detik mulai lagu paling kecil 0.',
            'musik_mulai.max' => 'Detik mulai lagu paling besar 600.',
            'suasana.in' => 'Suasana tidak dikenal.',
            'narration_text.max' => 'Teks narasi maksimal '.StudioVideo::NARRATION_TEXT_MAX.' karakter.',
        ];
    }
}
