<?php

/**
 * Master koneksi pelanggan: saluran yang dipakai untuk tombol hubungi CS dan pesan otomatis ke pelanggan.
 * Nilai di Pengaturan (`connection.channels`): `auto` mengikuti tabel di bawah menurut APP_ENV; selain itu Super Admin memilih
 * `both`, `whatsapp`, `email`, atau `off` untuk lingkungan itu. Pengaturan tersimpan di database tiap lingkungan.
 */
return [
    'defaults' => [
        'local' => 'both',
        'testing' => 'both',
        'development' => 'email',
        'dev' => 'email',
        'staging' => 'email',
        'production' => 'both',
    ],

    // Dipakai bila APP_ENV tidak ada di tabel.
    'fallback' => 'both',
];
