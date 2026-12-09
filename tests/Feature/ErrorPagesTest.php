<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Halaman galat toko bermaskot (17 kode, pose 3D per kode): 404 di dalam layout toko, kode lain mandiri; /api/* tetap JSON. */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_store_url_shows_the_mascot_404_in_indonesian(): void
    {
        $this->get('/tidak-ada')
            ->assertNotFound()
            ->assertSee('Halaman tidak ditemukan')
            ->assertSee('err-mascot', false)
            ->assertSee('images/mascot/pose/tuffero-404.webp', false)
            ->assertSee('js/tuffero-error.js', false)
            ->assertSee('noindex', false);
    }

    public function test_404_follows_the_locale_cookie(): void
    {
        $this->withUnencryptedCookie('tuffero_locale', 'en')
            ->get('/tidak-ada')
            ->assertNotFound()
            ->assertSee('Page not found');
    }

    public function test_unknown_api_url_stays_json(): void
    {
        $this->getJson('/api/v1/tidak-ada')->assertNotFound()->assertJsonMissing(['err-mascot']);
    }

    /** @return array<string, array{int, string}> */
    public static function standaloneCodes(): array
    {
        return [
            '400' => [400, 'Permintaan tidak bisa dibaca'],
            '401' => [401, 'Masuk dulu, ya'],
            '402' => [402, 'Pembayaran belum selesai'],
            '403' => [403, 'Akses ditolak'],
            '405' => [405, 'Halaman ini tidak dibuka dengan cara itu'],
            '408' => [408, 'Waktunya habis'],
            '409' => [409, 'Datanya baru saja berubah'],
            '410' => [410, 'Halaman ini sudah tidak ada'],
            '413' => [413, 'Berkasnya terlalu besar'],
            '419' => [419, 'Sesi sudah berakhir'],
            '422' => [422, 'Ada isian yang belum sesuai'],
            '429' => [429, 'Terlalu banyak permintaan'],
            '500' => [500, 'Ada yang tidak beres'],
            '502' => [502, 'Sambungan ke server terputus'],
            '503' => [503, 'Sedang dipercantik'],
            '504' => [504, 'Server terlalu lama menjawab'],
        ];
    }

    #[DataProvider('standaloneCodes')]
    public function test_standalone_error_views_render_without_the_store_layout(int $code, string $title): void
    {
        $html = view("errors.$code")->render();

        $this->assertStringContainsString($title, $html);
        $this->assertStringContainsString('err-mascot', $html);
        $this->assertStringContainsString("images/mascot/pose/tuffero-$code.webp", $html);
        $this->assertFileExists(public_path("images/mascot/pose/tuffero-$code.webp"));
        $this->assertMatchesRegularExpression('/class="err-fx" data-fx="[a-z]+"/', $html);
        $this->assertStringNotContainsString('tf-store-data', $html);
        // Tombol memakai data-err-action, bukan onclick inline (siap untuk CSP tanpa unsafe-inline).
        $this->assertStringNotContainsString('onclick=', $html);
    }

    public function test_every_standalone_code_has_english_copy(): void
    {
        $id = require lang_path('id/errors.php');
        $en = require lang_path('en/errors.php');

        $this->assertSame(array_keys($id), array_keys($en));
        foreach (array_keys(self::standaloneCodes()) as $code) {
            $this->assertNotEmpty($en[$code]['title'] ?? null, "Teks Inggris $code belum ada");
        }
    }

    public function test_real_http_errors_render_the_mascot_page(): void
    {
        $this->app['router']->get('/__gone', fn () => abort(410));
        $this->app['router']->post('/__only-post', fn () => 'ok');

        $this->get('/__gone')->assertStatus(410)->assertSee('Halaman ini sudah tidak ada');
        // GET ke rute POST ditangkap Route::fallback toko (404); 405 muncul untuk metode lain.
        $this->put('/__only-post')->assertStatus(405)->assertSee('tuffero-405.webp', false);
    }

    public function test_429_shows_the_retry_after_seconds(): void
    {
        $this->app['router']->get('/__limit', fn () => abort(429, '', ['Retry-After' => 42]));

        $this->get('/__limit')->assertStatus(429)->assertSee('42 detik');
    }
}
