<?php

namespace App\Services\Chat;

/**
 * Model bahasa untuk jawaban chat toko (D-081, D-164). Claude jadi implementasi pertama; tes memakai pengganti palsu.
 */
interface ChatModel
{
    /**
     * Jawab percakapan. Model boleh memanggil tool baca-saja lewat $runTool (dijalankan server), lalu memberi jawaban akhir
     * berupa teks, SKU produk yang disarankan, dan saran pertanyaan lanjutan.
     *
     * @param  list<array{role: 'user'|'assistant', text: string}>  $messages  percakapan, dimulai pesan pelanggan
     * @param  list<array<string, mixed>>  $tools  definisi tool (ChatTools::definitions())
     * @param  callable(string, array<string, mixed>): array<string, mixed>  $runTool
     * @return array{reply: string, products: list<string>, suggestions: list<string>}|null null bila ditolak atau kosong
     *
     * @throws ChatModelException bila layanan model tidak bisa dihubungi atau menolak permintaan
     */
    public function reply(string $system, array $messages, array $tools, callable $runTool): ?array;
}
