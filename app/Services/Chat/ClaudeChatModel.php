<?php

namespace App\Services\Chat;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Messages\ToolUseBlock;

/**
 * Jawaban chat lewat Claude API dengan paket resmi Anthropic (D-061, D-081, D-164). Kunci hanya dari .env server.
 * Loop tool dijalankan di sini; tool sendiri dijalankan server lewat $runTool. Jawaban akhir berupa JSON terstruktur.
 * Isi percakapan dan hasil tool tidak ditulis ke log; pesan galat hanya menyebut jenis kegagalan.
 */
class ClaudeChatModel implements ChatModel
{
    /** Termasuk token berpikir model; jawaban dibatasi ±80 kata lewat prompt, jadi ini longgar. */
    private const MAX_TOKENS = 2048;

    /** Putaran tool paling banyak per pertanyaan; lewat dari ini dianggap gagal menjawab (widget menawarkan WhatsApp). */
    private const MAX_ROUNDS = 4;

    private const FORMAT = [
        'type' => 'json_schema',
        'schema' => [
            'type' => 'object',
            'properties' => [
                'reply' => ['type' => 'string', 'description' => 'Answer shown to the customer, plain text'],
                'products' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'SKUs from the catalog to show as product cards, at most 3, or empty'],
                'suggestions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Up to 3 short follow-up questions the customer may tap, in the customer\'s language, or empty'],
            ],
            'required' => ['reply', 'products', 'suggestions'],
            'additionalProperties' => false,
        ],
    ];

    public function reply(string $system, array $messages, array $tools, callable $runTool): ?array
    {
        $key = config('services.anthropic.key');
        if (! is_string($key) || $key === '') {
            throw new ChatModelException('ANTHROPIC_API_KEY belum diisi.');
        }

        $client = new Client(
            apiKey: $key,
            baseUrl: (string) config('services.anthropic.base_url'),
            // Pelanggan menunggu di chat: satu kali coba ulang saja, lalu widget menawarkan WhatsApp.
            requestOptions: ['timeout' => (float) config('services.anthropic.timeout'), 'maxRetries' => 1],
        );
        $workspace = config('services.anthropic.workspace_id');
        $conversation = array_map(fn (array $message) => ['role' => $message['role'], 'content' => $message['text']], $messages);

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            try {
                $message = $client->messages->create(
                    maxTokens: self::MAX_TOKENS,
                    messages: $conversation,
                    model: (string) config('services.anthropic.models.chat'),
                    // Aturan, katalog, dan FAQ sama untuk semua pelanggan: di-cache agar permintaan berikutnya lebih murah.
                    system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
                    // Medium: memilih tool dan mengisi argumennya lebih tepat daripada low, masih cepat untuk chat (D-164).
                    outputConfig: ['effort' => 'medium', 'format' => self::FORMAT],
                    tools: $tools,
                    workspaceID: is_string($workspace) && $workspace !== '' ? $workspace : null,
                );
            } catch (APIException $exception) {
                throw new ChatModelException('Claude API gagal: '.class_basename($exception), previous: $exception);
            }

            if ($message->stopReason !== 'tool_use') {
                // Ditolak pengaman model atau terpotong: widget menjawab dengan tawaran WhatsApp.
                return $message->stopReason === 'end_turn' ? $this->parse($message->content) : null;
            }

            $results = [];
            foreach ($message->content as $block) {
                if ($block instanceof ToolUseBlock) {
                    $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => (string) json_encode($runTool($block->name, $block->input))];
                }
            }
            $conversation[] = ['role' => 'assistant', 'content' => $message->content];
            $conversation[] = ['role' => 'user', 'content' => $results];
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $content
     * @return array{reply: string, products: list<string>, suggestions: list<string>}|null
     */
    private function parse(array $content): ?array
    {
        $text = '';
        foreach ($content as $block) {
            if (($block->type ?? null) === 'text') {
                $text .= $block->text;
            }
        }
        $data = json_decode($text, true);
        if (! is_array($data) || ! is_string($data['reply'] ?? null) || trim($data['reply']) === '') {
            return null;
        }

        $strings = fn ($list) => array_values(array_filter(is_array($list) ? $list : [], 'is_string'));

        return ['reply' => trim($data['reply']), 'products' => $strings($data['products'] ?? []), 'suggestions' => $strings($data['suggestions'] ?? [])];
    }
}
