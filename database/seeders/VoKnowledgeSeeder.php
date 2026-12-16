<?php

namespace Database\Seeders;

use App\Models\VoKnowledgeItem;
use Illuminate\Database\Seeder;

/**
 * Data pelajaran AI Skrip VO awal (15 Des 2026): gaya bahasa dan kata dari MASTER KNOWLEDGE tim marketing, dan contoh naskah
 * staf per brand dan gaya (typo dirapikan). Naskah dengan klaim kesehatan, nama orang lain, sindiran politik, atau yang
 * mempermalukan pelanggan sengaja tidak dimasukkan. Fakta produk (harga, masa simpan) tidak diisi: fakta tetap ditulis di prompt.
 * Dijalankan saat deploy (db:seed), jadi hanya mengisi bila tabel masih kosong dan tidak menimpa suntingan admin.
 */
class VoKnowledgeSeeder extends Seeder
{
    public function run(): void
    {
        if (VoKnowledgeItem::exists()) {
            return;
        }

        $items = json_decode((string) file_get_contents(__DIR__.'/data/vo_knowledge.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($items as $order => $item) {
            VoKnowledgeItem::create([
                'brand' => $item['brand'],
                'kind' => $item['kind'],
                'style' => $item['style'] ?? null,
                'title' => $item['title'],
                'body' => $item['body'],
                'sort_order' => $order,
            ]);
        }
    }
}
