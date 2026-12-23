<?php

use App\Services\DokuService;
use App\Services\MidtransService;

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Midtrans and Biteship keys live only in the server .env (BR-20); never expose them to the frontend.
    // DOKU Checkout (D-169). Kunci Sandbox dan Production berbeda; sesuaikan dengan DOKU_IS_PRODUCTION.
    'doku' => [
        'client_id' => env('DOKU_CLIENT_ID'),
        'secret_key' => env('DOKU_SECRET_KEY'),
        'is_production' => (bool) env('DOKU_IS_PRODUCTION', false),
        // Kode metode DOKU dipisah koma lewat DOKU_PAYMENT_METHODS; `all` = ikuti dashboard DOKU. Bawaan QRIS, VA, kartu.
        'payment_methods' => (function (): array {
            $value = trim((string) env('DOKU_PAYMENT_METHODS', ''));

            if ($value === 'all') {
                return [];
            }

            return $value === ''
                ? DokuService::DEFAULT_PAYMENT_METHODS
                : array_values(array_filter(array_map('trim', explode(',', $value))));
        })(),
    ],

    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
        // Metode di jendela bayar (keputusan pemilik 2026-11-07): QRIS, virtual account, dan kartu. Ganti lewat MIDTRANS_ENABLED_PAYMENTS
        // (kode Snap dipisah koma); isi `all` untuk tanpa batas (semua metode aktif di dashboard Midtrans).
        'enabled_payments' => (function (): array {
            $value = trim((string) env('MIDTRANS_ENABLED_PAYMENTS', ''));

            if ($value === 'all') {
                return [];
            }

            return $value === ''
                ? MidtransService::DEFAULT_PAYMENT_METHODS
                : array_values(array_filter(array_map('trim', explode(',', $value))));
        })(),
    ],

    // Claude API (D-061): kunci hanya di .env server, tidak pernah ke frontend atau log. Model dipilih per tugas;
    // bawaannya model terkecil dan termurah (Haiku 5.5). Naikkan ke claude-sonnet-5-5 lewat .env bila mutu kurang.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
        'version' => env('ANTHROPIC_VERSION', '2026-10-21'),
        'workspace_id' => env('ANTHROPIC_WORKSPACE_ID'),
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 30),
        // Matikan jawaban AI di chat tanpa deploy: CHAT_AI_ENABLED=false. Tanpa kunci API, chat juga tidak memakai AI.
        'chat_enabled' => (bool) env('CHAT_AI_ENABLED', true),
        // Pembuat draf konten AI Marketing (D-079): matikan tanpa deploy dengan MARKETING_AI_ENABLED=false. Riset tren memakai
        // pencarian web, yang harus diaktifkan di Claude Console organisasi.
        'marketing_enabled' => (bool) env('MARKETING_AI_ENABLED', true),
        // Kotak laporan AI di halaman Laporan (D-260): matikan tanpa deploy dengan REPORT_AI_ENABLED=false.
        'report_enabled' => (bool) env('REPORT_AI_ENABLED', true),
        'marketing_timeout' => (int) env('ANTHROPIC_MARKETING_TIMEOUT', 120),
        'models' => [
            'translation' => env('ANTHROPIC_MODEL_TRANSLATION', 'claude-haiku-5-5'),
            'product_intake' => env('ANTHROPIC_MODEL_PRODUCT_INTAKE', 'claude-haiku-5-5'),
            // Chat toko (D-081). Haiku 5.5 cukup untuk menjawab dari katalog dan FAQ.
            'chat' => env('ANTHROPIC_MODEL_CHAT', 'claude-haiku-5-5'),
            // Draf konten marketing (D-079): mutu tulisan lebih penting daripada biaya, jadi bawaannya Sonnet 5.5.
            'marketing' => env('ANTHROPIC_MODEL_MARKETING', 'claude-sonnet-5-5'),
            // Ringkasan angka Laporan (D-260), disetujui memakai Haiku 5.5.
            'report' => env('ANTHROPIC_MODEL_REPORT', 'claude-haiku-5-5'),
        ],
    ],

    // Penerima laporan riset dari Hermes Agent (D-079). Token minimal 32 karakter; kosong = penerima mati (404).
    // Buat dengan `php -r "echo bin2hex(random_bytes(32));"`. Token ini hanya untuk Hermes dan tidak dipakai di tempat lain.
    'hermes' => [
        'token' => env('HERMES_INGEST_TOKEN'),
        // Token baca metrik konten (D-150), terpisah dari token kiriman draf. Minimal 32 karakter; kosong = endpoint mati (404).
        'read_token' => env('HERMES_READ_TOKEN'),
    ],

    // Editor video di laptop (D-163): membaca storyboard dan foto acuan draf video yang sudah disetujui. Hanya baca,
    // tanpa data pelanggan. Minimal 32 karakter; kosong = endpoint mati (404). Terpisah dari token Hermes.
    'video_editor' => [
        'token' => env('VIDEO_EDITOR_TOKEN'),
    ],

    // Pekerja produksi video di laptop editor (D-166): token tulis terpisah dari token baca editor.
    'video_worker' => [
        'token' => env('VIDEO_WORKER_TOKEN'),
    ],

    'biteship' => [
        'key' => env('BITESHIP_API_KEY'),
        'base_url' => env('BITESHIP_BASE_URL', 'https://api.biteship.com'),
        // Cadangan kode pos asal: dipakai hanya bila gudang aktif belum punya kode pos (halaman Gudang di admin).
        'origin_postal_code' => env('BITESHIP_ORIGIN_POSTAL_CODE'),
        // Batas cek tarif per hari untuk seluruh toko; tiap cek memotong 5 pts saldo (D-076). 0 = tanpa batas.
        'daily_rate_limit' => (int) env('BITESHIP_DAILY_RATE_LIMIT', 200),
        // Batas panggilan pelacakan paket per hari untuk seluruh toko (hasil sukses di-cache 15 menit). 0 = tanpa batas.
        'daily_tracking_limit' => (int) env('BITESHIP_DAILY_TRACKING_LIMIT', 500),
        // Rahasia bersama untuk webhook Biteship (dashboard Biteship, header X-Biteship-Secret). Kosong = webhook ditolak semua.
        'webhook_secret' => env('BITESHIP_WEBHOOK_SECRET'),
        // Host foto bukti terima kurir yang boleh diunduh (D-234), dipisah koma. Host lain dilewati dan dicatat di log.
        'proof_hosts' => env('BITESHIP_PROOF_HOSTS', 'imgproxy.sicepat.com,general.jntexpress.id,jmsfile.jntexpress.id'),
    ],

    // OTP WhatsApp (D-093). Token hanya di .env server; tanpa token, pengiriman di luar local ditolak.
    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'otp_template' => env('WHATSAPP_OTP_TEMPLATE'),
        'otp_language' => env('WHATSAPP_OTP_LANGUAGE', 'id'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v27.0'),
        // OTP untuk checkout tamu (D-208: bawaan mati; Turnstile dan batas per IP penggantinya). Nyalakan hanya bila Meta dan Turnstile siap,
        // karena tanpa itu tamu tidak bisa checkout. Verifikasi nomor member dan pendaftaran tidak terpengaruh.
        'otp_required' => (bool) env('WHATSAPP_OTP_REQUIRED', false),
        // Webhook Meta: token verifikasi bebas (diisi sama di dashboard Meta) dan App Secret untuk tanda tangan.
        'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
    ],

    // Rahasia Turnstile untuk memeriksa token di server. Kosong di luar local berarti permintaan ditolak.
    'turnstile' => [
        'secret' => env('TURNSTILE_SECRET_KEY'),
        // Site key memang publik (dipakai widget di browser).
        'site_key' => env('TURNSTILE_SITE_KEY'),
    ],

    // Data SEO untuk dashboard (D-152 Fase 2). Kosong berarti halaman Search Console tampil "belum terhubung" dan tidak ada
    // panggilan ke Google. Berkas JSON service account disimpan di server di luar folder publik, tidak pernah di Git.
    'google_seo' => [
        'property' => env('GOOGLE_SC_PROPERTY'),
        'credentials_path' => env('GOOGLE_SC_CREDENTIALS_PATH'),
        'pagespeed_key' => env('GOOGLE_PAGESPEED_API_KEY'),
    ],

    // Masuk pelanggan dengan Google (D-051). Kosong berarti tombol Google menampilkan "belum tersedia".
    // API resmi akun media sosial Tuffero (OQ-31, D-216), hanya membaca insight akun sendiri. Kosong = tombol Hubungkan
    // menampilkan "belum diatur". Redirect bawaan: /api/v1/admin/social-connections/{platform}/callback di APP_URL.
    // Instagram lewat Unified Login (D-253): App ID/Secret Meta dan ID konfigurasi login dari dasbor Meta.
    'instagram' => [
        'client_id' => env('INSTAGRAM_CLIENT_ID'),
        'client_secret' => env('INSTAGRAM_CLIENT_SECRET'),
        'config_id' => env('INSTAGRAM_CONFIG_ID'),
        'redirect' => env('INSTAGRAM_REDIRECT_URI'),
        'graph_version' => env('INSTAGRAM_GRAPH_VERSION', 'v27.0'),
    ],

    'tiktok' => [
        'client_key' => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        'redirect' => env('TIKTOK_REDIRECT_URI'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
    ],

    // Aplikasi toko Android dan iPhone tahap A (D-224). ID aplikasi tetap selamanya; tahap B memakai ID yang sama.
    // Rahasia (kunci .p8 Apple, akun layanan Firebase) berupa path berkas di server, di luar repo dan di luar folder publik.
    'mobile_app' => [
        'android_package' => env('APP_ANDROID_PACKAGE', 'com.tuffero.app'),
        // Sidik jari SHA-256 sertifikat Play App Signing dan sertifikat upload, dipisah koma (bukan rahasia).
        'android_sha256' => array_values(array_filter(array_map('trim', explode(',', (string) env('APP_ANDROID_SHA256', ''))))),
        'ios_bundle_id' => env('APP_IOS_BUNDLE_ID', 'com.tuffero.app'),
        'apple_team_id' => env('APPLE_TEAM_ID'),
        'apple_key_id' => env('APPLE_SIGN_IN_KEY_ID'),
        'apple_key_path' => env('APPLE_SIGN_IN_KEY_PATH'),
        // Client ID OAuth Google iOS (bukan rahasia). Android memakai GOOGLE_CLIENT_ID web sebagai audience ID token.
        'google_ios_client_id' => env('GOOGLE_IOS_CLIENT_ID'),
        'fcm_project_id' => env('FIREBASE_PROJECT_ID'),
        'fcm_credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    // Web Push aplikasi admin (D-202). Kunci dibuat sekali per lingkungan dengan `php artisan webpush:vapid`.
    // Kosong berarti kartu notifikasi di Profil menampilkan "belum disiapkan" dan tidak ada push yang dikirim.
    'webpush' => [
        'public_key' => env('WEBPUSH_VAPID_PUBLIC_KEY'),
        'private_key' => env('WEBPUSH_VAPID_PRIVATE_KEY'),
        'subject' => env('WEBPUSH_VAPID_SUBJECT', 'mailto:macaron.tuffero@gmail.com'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
