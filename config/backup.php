<?php

/*
 * Backup database dan berkas unggahan (SEC-14, DATA-05, LOG-06). Tidak ada rahasia di sini: kunci publik GPG dan konfigurasi
 * rclone (berisi kunci Backblaze B2) disimpan di server di luar folder aplikasi, dan hanya path atau nama remote-nya yang
 * dibaca dari .env. Kunci privat GPG tidak pernah ada di server (lihat docs/infrastructure/DEPLOYMENT_RUNBOOK.md, Backup dan Restore).
 */
return [

    // Folder kerja lokal; di luar storage/app supaya tidak ikut terarsip dan tidak bisa dibuka dari web.
    'path' => env('BACKUP_PATH', storage_path('backups')),

    // Berkas kunci publik GPG (.asc) penerima backup. Kosong = backup gagal (tidak pernah menyimpan backup tanpa enkripsi).
    'gpg_public_key' => env('BACKUP_GPG_PUBLIC_KEY'),

    'binaries' => [
        'gpg' => env('BACKUP_GPG_BINARY', 'gpg'),
        'mysqldump' => env('BACKUP_MYSQLDUMP_BINARY', 'mysqldump'),
        'mysql' => env('BACKUP_MYSQL_BINARY', 'mysql'),
        'tar' => env('BACKUP_TAR_BINARY', 'tar'),
        'rclone' => env('BACKUP_RCLONE_BINARY', 'rclone'),
    ],

    // Tujuan rclone, mis. "b2tuffero:tuffero-backup/production". Kosong = hanya lokal (kartu Kesehatan sistem: Periksa).
    'rclone_remote' => env('BACKUP_RCLONE_REMOTE'),

    // Batas waktu satu unggahan rclone (detik). Backup penuh ±300 MB dari koneksi ±0,7 MB/s butuh lebih dari 1 jam (uji 30 Nov 2026).
    'upload_timeout' => (int) env('BACKUP_UPLOAD_TIMEOUT', 3 * 3600),

    // URL heartbeat Better Stack, dipanggil setelah backup sukses. Kosong = tidak ada ping.
    'heartbeat_url' => env('BACKUP_HEARTBEAT_URL'),

    // Disetujui 30 Nov 2026: RPO database 6 jam, berkas harian, RTO 4 jam; off-site 14 hari + salinan Minggu 8 minggu
    // (retensi off-site diatur lifecycle bucket B2, bukan skrip ini, karena kunci server hanya-tulis).
    'keep_local_days' => (int) env('BACKUP_KEEP_LOCAL_DAYS', 3),
    'database_stale_hours' => 7,
    'files_stale_hours' => 26,

    // Isi storage/app yang diarsip (gambar produk, video, unggahan).
    'storage_dirs' => ['public', 'private'],

    // Jumlah baris tabel ini dicatat di manifest dan dicocokkan saat restore. Hanya angka, tanpa isi.
    'counted_tables' => ['users', 'orders', 'order_items', 'payment_events', 'shipments', 'inventory_stocks', 'stock_movements', 'products', 'product_images', 'refunds', 'migrations'],
];
