<?php

namespace Tests;

use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * Penjaga: RefreshDatabase menjalankan migrate:fresh. Bila cache konfigurasi (config:cache atau optimize) membuat uji
     * mengabaikan phpunit.xml, uji akan mengosongkan database asli. Dicek sebelum trait uji jalan, jadi berhenti lebih dulu.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        if ($connection !== 'sqlite' || $database !== ':memory:') {
            throw new \RuntimeException("Uji dihentikan: koneksi \"{$connection}\" bukan SQLite in-memory. Jalankan php artisan config:clear lalu ulangi.");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Ringkasan Super Admin menyimpan hasil pemeriksaan 60 detik. Uji mengubah konfigurasi di tengah jalan dan membaca ulang,
        // jadi cache itu dimatikan di sini; ia diuji sendiri di DashboardHealthCacheTest.
        config(['dashboard.health_cache_seconds' => 0]);

        // Tidak ada uji yang boleh memanggil internet sungguhan: permintaan yang tidak dipalsukan Http::fake gagal, bukan terkirim.
        // Pernah terjadi: token WhatsApp di .env lokal membuat uji mengirim ke API Meta (D-251).
        Http::preventStrayRequests();

        // Cek password bocor (D-177) memanggil layanan luar; di uji dianggap tidak bocor. Uji yang membutuhkannya mengganti ikatan ini.
        $this->app->instance(UncompromisedVerifier::class, new class implements UncompromisedVerifier
        {
            public function verify($data): bool
            {
                return true;
            }
        });
    }
}
