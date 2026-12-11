<?php

/*
 * Produksi video dari draf (D-166). Alat menentukan jalur produksi di laptop editor; gaya hanya untuk alat yang punya gaya.
 * Alat tanpa daftar gaya (rekaman staf, Veo) menyembunyikan pilihan gaya di dashboard dan menolak gaya yang dikirim.
 * Menambah My Style Lemo baru: tambahkan satu baris di `lemo.styles` (kunci = slug di ~/lemo-my-styles).
 */
return [
    'video_tools' => [
        'staff' => [
            'label' => 'Rekaman staf',
            'hint' => 'Foto dan rekaman tim.',
            'styles' => [],
        ],
        'lemo' => [
            'label' => 'Lemo',
            'hint' => 'Animasi kode, My Style.',
            'styles' => [
                // Tujuh gaya yang sama dengan Studio Video (D-182), dipilih tim marketing per draf.
                'caption-news' => 'Caption News',
                'tuffero-kabar-dapur' => 'Kabar Dapur',
                'tuffero-sketsa-dapur' => 'Sketsa',
                'tuffero-peta-isometrik' => 'Peta Isometrik',
                'tuffero-etalase-kaca' => 'Etalase Kaca',
                'tuffero-buku-popup' => 'Buku Pop-up',
                'tuffero-miniatur' => 'Miniatur',
            ],
        ],
        'kit3d' => [
            'label' => 'Kit 3D',
            'hint' => 'Animasi 3D bedah/rakit.',
            'styles' => [
                'A' => 'A · Bedah',
                'B' => 'B · Rakit dari nol',
                'C' => 'C · Campuran',
            ],
        ],
        'veo' => [
            'label' => 'Veo',
            'hint' => 'Dibuat AI, min. 2 foto.',
            'styles' => [],
        ],
    ],

    // Studio Video (D-167, D-210): satu tempat produksi video, untuk video bebas Pemilik/Super Admin dan video brand tim Marketing. Gaya Lemo
    // dipakai sebagai teknik animasi; warna, font, dan isi mengikuti prompt, bukan brand Tuffero.
    'studio_tools' => [
        // D-210: video dari bahan tim (klip, foto, suara VO unggahan atau suara AI), disusun AI jadi satu video. Tersembunyi sampai
        // STUDIO_STAFF_ENABLED=true, yang dinyalakan setelah pekerja laptop membaca bahan dari dashboard (Fase 2).
        'staff' => [
            'label' => 'Rekaman staf',
            'hint' => 'Klip, foto, dan suara VO tim, disusun AI jadi satu video.',
            'styles' => [],
            'enabled' => (bool) env('STUDIO_STAFF_ENABLED', false),
        ],
        'lemo' => [
            'label' => 'Lemo',
            'hint' => 'Animasi kode.',
            'styles' => [
                'caption-news' => 'Caption News',
                'tuffero-kabar-dapur' => 'Kabar Dapur',
                'tuffero-sketsa-dapur' => 'Sketsa',
                'tuffero-peta-isometrik' => 'Peta Isometrik',
                'tuffero-etalase-kaca' => 'Etalase Kaca',
                'tuffero-buku-popup' => 'Buku Pop-up',
                'tuffero-miniatur' => 'Miniatur',
            ],
        ],
        'kit3d' => [
            'label' => 'Kit 3D',
            'hint' => 'Animasi 3D bedah/rakit, atau tokoh clay.',
            'styles' => [
                'A' => 'A · Bedah',
                'B' => 'B · Rakit dari nol',
                'C' => 'C · Campuran',
                // Tokoh dan set dari tanah liat (gaya "Clean & simple"), mulut mengikuti suara; hanya Studio Video.
                'D' => 'D · Clay',
            ],
        ],
        'veo' => [
            'label' => 'Veo',
            // D-197: gambar Nano Banana 2.1 + klip Gemini Omni Flash lewat Gemini API dari laptop pekerja, batas Rp200rb/video, Rp1jt/bulan.
            'hint' => 'Klip AI Google, otomatis. Kira-kira Rp65-140 ribu per Reels 30 detik.',
            'styles' => [],
        ],
        // Blender (D-195, D-209): terpasang di PC pekerja (5.3.1, RTX 3050), render Cycles GPU. Tersembunyi sampai
        // STUDIO_BLENDER_ENABLED=true, yang dinyalakan setelah uji render. Kunci gaya dipakai templat pekerja blender.md.
        'blender' => [
            'label' => 'Blender',
            'hint' => 'Film 3D penuh di Blender, mutu tertinggi. Render bisa berjam-jam.',
            'styles' => [
                'produk-studio' => 'Produk Studio',
                'realistis-sinematik' => 'Realistis Sinematik',
                'toon' => 'Toon / Kartun',
                'clay' => 'Clay',
                'miniatur' => 'Miniatur / Diorama',
                'suasana-waktu' => 'Suasana Waktu',
            ],
            'enabled' => (bool) env('STUDIO_BLENDER_ENABLED', false),
        ],
    ],

    // Bahasa narasi Studio Video.
    'studio_languages' => [
        'id' => 'Indonesia',
        'en' => 'Inggris',
        'jv' => 'Jawa',
        'ms' => 'Melayu',
        'zh' => 'Mandarin',
        'ja' => 'Jepang',
        'ko' => 'Korea',
        'ar' => 'Arab',
    ],

    // Prompt Studio Video (karakter).
    'studio_prompt_max' => 15000,

    // Suara narasi yang bisa dipilih di Studio Video dan Draf Konten (D-177). Kunci sama dengan brand.json suara.pilihan di
    // laptop editor (tuffero-video). Memilih suara Google di formulir = izin pemilik; cadangan otomatis tetap bertanya dulu.
    'voices' => [
        'velora' => ['label' => 'Velora', 'gender' => 'Cewek', 'provider' => 'ElevenLabs', 'hint' => 'Hangat, muda, santai.'],
        'satria' => ['label' => 'Satria', 'gender' => 'Cowok', 'provider' => 'ElevenLabs', 'hint' => 'Hangat, santai.'],
        'aoede' => ['label' => 'Aoede', 'gender' => 'Cewek', 'provider' => 'Google', 'hint' => 'Ringan, gratis 10 narasi/hari.'],
        'achird' => ['label' => 'Achird', 'gender' => 'Cowok', 'provider' => 'Google', 'hint' => 'Ramah, gratis 10 narasi/hari.'],
    ],
    'voice_default' => 'velora',

    // Sisa kredit ElevenLabs di bawah ini = suara ElevenLabs dikunci di formulir. 1.000 ≈ narasi satu part Reels (laporan kredit 3 Des 2026).
    'elevenlabs_low_credits' => (int) env('ELEVENLABS_LOW_CREDITS', 1000),
    // Unggahan pekerja: preview dan final MP4 (KB), cover gambar (KB).
    'video_max_kb' => 102400,
    // Bahan video draf (foto acuan per adegan dan Bahan tambahan, 4 Des 2026): MP4 atau MOV, KB. Dipilih pemilik 100 MB.
    'reference_video_max_kb' => 102400,
    'cover_max_kb' => 5120,

    // Prompt revisi Marketing ke pekerja (karakter).
    'revision_prompt_max' => 2000, // kolom revisi 1000 karakter + daftar nama lampiran acuan (D-168)

    // Pekerjaan berjalan tanpa laporan selama ini dianggap macet dan ditandai gagal (menit).
    'job_stale_minutes' => 30,

    // Penyimpanan video (D-170), dijalankan `videos:prune` tiap hari. Preview: hanya N versi terakhir (ditambah versi dasar
    // yang sedang dipilih). Final dan cover: dihapus permanen sekian hari setelah diunggah. Bahan Studio: dihapus sekian hari
    // setelah final diunggah, dengan pemberitahuan sekian hari sebelumnya.
    'preview_keep' => 2,
    'final_keep_days' => 60,
    'asset_keep_days' => 7,
    'asset_notice_days' => 2,
];
