<?php

namespace App\Services\Reports;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;

/**
 * Ringkasan Laporan lewat Claude API dengan paket resmi Anthropic (D-061, D-260). Kunci hanya dari .env server.
 * Isi permintaan, angka, dan jawaban tidak ditulis ke log.
 */
class ClaudeReportModel
{
    /** Termasuk token berpikir model; panjang jawaban dibatasi lewat prompt. */
    private const MAX_TOKENS = 8000;

    /** Lebih longgar dari `services.anthropic.timeout` (30): uji 23 Des 2026 dengan effort medium butuh 26 detik. */
    private const TIMEOUT = 60.0;

    private const FORMAT = [
        'type' => 'json_schema',
        'schema' => [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'description' => 'Jawaban utama, 1 sampai 3 kalimat, teks biasa'],
                'findings' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Paling banyak 5 temuan, masing-masing satu kalimat dengan angkanya'],
                'suggestions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Paling banyak 3 saran tindakan yang didukung data, atau kosong'],
            ],
            'required' => ['summary', 'findings', 'suggestions'],
            'additionalProperties' => false,
        ],
    ];

    /** @return array{summary: string, findings: list<string>, suggestions: list<string>} */
    public function write(string $system, string $prompt): array
    {
        $workspace = config('services.anthropic.workspace_id');
        $client = new Client(
            apiKey: (string) config('services.anthropic.key'),
            baseUrl: (string) config('services.anthropic.base_url'),
            // Staf menunggu di halaman: paling lama TIMEOUT detik, tanpa coba ulang otomatis.
            requestOptions: ['timeout' => self::TIMEOUT, 'maxRetries' => 0],
        );

        try {
            $message = $client->messages->create(
                maxTokens: self::MAX_TOKENS,
                messages: [['role' => 'user', 'content' => $prompt]],
                model: (string) config('services.anthropic.models.report'),
                system: $system,
                outputConfig: ['effort' => 'low', 'format' => self::FORMAT],
                workspaceID: is_string($workspace) && $workspace !== '' ? $workspace : null,
            );
        } catch (APIException $exception) {
            throw new ReportModelException('Claude API gagal: '.class_basename($exception).'. Coba lagi sebentar lagi.', previous: $exception);
        }

        if ($message->stopReason !== 'end_turn') {
            throw new ReportModelException($message->stopReason === 'refusal'
                ? 'Claude menolak permintaan ini. Ubah kalimatnya lalu coba lagi.'
                : 'Jawaban Claude tidak lengkap. Coba lagi.');
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        return $this->parse($text);
    }

    /** @return array{summary: string, findings: list<string>, suggestions: list<string>} */
    private function parse(string $text): array
    {
        $data = json_decode($text, true);
        if (! is_array($data) || ! is_string($data['summary'] ?? null) || trim($data['summary']) === '') {
            throw new ReportModelException('Jawaban Claude tidak bisa dibaca. Coba lagi.');
        }

        $strings = fn (mixed $list, int $max): array => array_slice(array_values(array_filter(is_array($list) ? $list : [], 'is_string')), 0, $max);

        return ['summary' => trim($data['summary']), 'findings' => $strings($data['findings'] ?? [], 5), 'suggestions' => $strings($data['suggestions'] ?? [], 3)];
    }
}
