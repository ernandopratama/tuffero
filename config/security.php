<?php

return [

    /*
    | Strict-Transport-Security (HSTS), hanya dikirim di production lewat HTTPS (SecurityHeadersMiddleware).
    | 0 = mati. Naikkan bertahap sesuai DEPLOYMENT_RUNBOOK.md: 300, lalu 86400, lalu 31536000 setelah semua
    | subdomain terbukti HTTPS. includeSubDomains dan preload sengaja tidak ada di sini: keduanya sulit dibatalkan
    | dan butuh persetujuan pemilik lebih dulu.
    */
    'hsts_max_age' => (int) env('HSTS_MAX_AGE', 0),

];
