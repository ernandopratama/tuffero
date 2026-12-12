<?php

return [

    /*
    | Strict-Transport-Security (HSTS), hanya dikirim di production lewat HTTPS (SecurityHeadersMiddleware).
    | 0 = mati. Naikkan bertahap sesuai DEPLOYMENT_RUNBOOK.md: 300, lalu 86400, lalu 31536000 setelah semua
    | subdomain terbukti HTTPS. includeSubDomains dan preload sengaja tidak ada di sini: keduanya sulit dibatalkan
    | dan butuh persetujuan pemilik lebih dulu.
    */
    'hsts_max_age' => (int) env('HSTS_MAX_AGE', 0),

    /*
    | Saat kunci situs (D-162) menyala, pengunjung tanpa akses dialihkan 302 ke alamat ini (mis. halaman
    | Segera Hadir di subdomain). 302, bukan 301, supaya Google tetap menyimpan tuffero.com dan redirect
    | hilang begitu kunci dimatikan. Kosong = tampilkan formulir password /akses seperti biasa.
    */
    'site_lock_redirect' => env('SITE_LOCK_REDIRECT_URL'),

    /*
    | D-208: paling banyak sekian pesanan tamu yang belum dibayar sekaligus per alamat IP. Jaringan seluler sering
    | berbagi IP, jadi jangan terlalu ketat. Kosong atau 0 kembali ke 5: batas ini tidak bisa dimatikan.
    */
    'guest_max_unpaid_per_ip' => (int) env('CHECKOUT_GUEST_MAX_UNPAID_PER_IP') ?: 5,

];
