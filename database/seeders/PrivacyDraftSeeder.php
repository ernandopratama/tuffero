<?php

namespace Database\Seeders;

use App\Models\TermsSection;
use Illuminate\Database\Seeder;

/**
 * Opsional (D-139): menyalin teks Kebijakan Privasi bawaan di lang/id dan lang/en menjadi butir awal di dashboard, sebagai DRAF
 * (tidak tayang), supaya Admin Toko tinggal menyunting lalu menayangkannya. Selama belum ada butir tayang, toko tetap memakai teks
 * bawaan itu. Tidak dipanggil DatabaseSeeder dan tidak menaikkan versi. Bila sudah ada butir Privasi, hanya butir bawaan yang judulnya
 * belum ada yang ditambahkan sebagai draf di urutan terakhir (mis. "Foto ulasan dan pengingat", D-217); butir yang ada tidak diubah.
 * Jalankan dengan php artisan db:seed --class=PrivacyDraftSeeder.
 */
class PrivacyDraftSeeder extends Seeder
{
    public function run(): void
    {
        $items = fn (string $locale) => collect(trans('store.pages.contact.legal.docs', [], $locale))->firstWhere('id', 'privasi')['items'] ?? [];
        $id = $items('id');
        $en = $items('en');
        $existing = TermsSection::where('type', TermsSection::PRIVACY)->pluck('title_id')->all();
        $order = (int) TermsSection::where('type', TermsSection::PRIVACY)->max('sort_order');
        $added = 0;

        foreach ($id as $i => [$titleId, $bodyId]) {
            if (in_array($titleId, $existing, true)) {
                continue;
            }
            TermsSection::create([
                'type' => TermsSection::PRIVACY,
                'sort_order' => $order + (++$added * 10),
                'title_id' => $titleId,
                'title_en' => $en[$i][0] ?? $titleId,
                'body_id' => $bodyId,
                'body_en' => $en[$i][1] ?? $bodyId,
                'is_published' => false,
            ]);
        }

        $this->command?->info($added.' butir Privasi disalin sebagai draf.');
    }
}
