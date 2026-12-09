<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\SystemHealthService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * Pengerasan production (SEC-03, SEC-13): HTTPS, HSTS, header keamanan, cookie, dan pemeriksaan security:check.
 */
class SecurityHardeningTest extends TestCase
{
    // Gerbang situs (D-162) membaca tabel pengaturan di setiap permintaan.
    use RefreshDatabase;

    /** Test client mengambil skema dari URL, bukan dari variabel server. */
    private const ROOT = 'https://localhost';

    protected function tearDown(): void
    {
        URL::forceScheme(null);

        parent::tearDown();
    }

    private function production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
    }

    /** Config yang lolos semua aturan production. */
    private function hardenedConfig(): void
    {
        config([
            'app.debug' => false,
            'app.url' => 'https://tuffero.com',
            'app.trusted_proxies' => ['173.245.48.0/20'],
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.encrypt' => true,
            'session.cookie' => '__Host-tuffero-session',
            'session.domain' => null,
            'session.path' => '/',
            'session.enforce_limits' => true,
            'security.hsts_max_age' => 31536000,
            'logging.channels.daily.level' => 'warning',
            'services.midtrans.server_key' => 'Mid-server-contoh',
            'services.midtrans.is_production' => true,
            'services.doku.client_id' => null,
            'services.biteship.key' => 'biteship_live.contoh',
        ]);
    }

    /** @return array<string, array{key: string, label: string, status: string, detail: string}> */
    private function checks(?bool $secure = true): array
    {
        return collect(app(SystemHealthService::class)->securityChecks($secure))->keyBy('key')->all();
    }

    public function test_security_headers_are_sent_without_hsts_outside_production(): void
    {
        config(['security.hsts_max_age' => 300]);

        $response = $this->get(self::ROOT.'/');

        $response->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('X-XSS-Protection')
            ->assertHeaderMissing('Strict-Transport-Security');
        $this->assertStringContainsString('camera=()', (string) $response->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('geolocation=(self)', (string) $response->headers->get('Permissions-Policy'));
    }

    public function test_report_only_csp_has_no_unsafe_eval_and_its_nonce_is_on_inline_scripts(): void
    {
        $response = $this->get('/');

        $policy = (string) $response->headers->get('Content-Security-Policy-Report-Only');
        $this->assertStringNotContainsString('unsafe-eval', $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([^']+)'/", $policy);
        preg_match("/'nonce-([^']+)'/", $policy, $match);
        $this->assertStringContainsString('<script nonce="'.$match[1].'">', (string) $response->getContent());
        // CSP yang ditegakkan belum berubah sampai laporan Report-Only bersih.
        $this->assertStringContainsString("'unsafe-inline'", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_report_only_csp_allows_the_vite_dev_server_outside_production_only(): void
    {
        $hot = tempnam(sys_get_temp_dir(), 'hot');
        file_put_contents($hot, 'http://[::1]:5174');
        Vite::useHotFile($hot);

        try {
            $policy = (string) $this->get('/')->headers->get('Content-Security-Policy-Report-Only');
            // IPv6 tidak sah di CSP, jadi hanya skemanya.
            $this->assertStringContainsString("font-src 'self' data: http:;", $policy);
            $this->assertStringContainsString('connect-src', $policy);
            $this->assertStringContainsString(' ws:', $policy);
            $this->assertStringNotContainsString('[::1]', $policy);

            file_put_contents($hot, 'http://localhost:5174');
            $policy = (string) $this->get('/')->headers->get('Content-Security-Policy-Report-Only');
            $this->assertStringContainsString("font-src 'self' data: http://localhost:5174", $policy);
            $this->assertStringContainsString('ws://localhost:5174', $policy);

            $this->production();
            $policy = (string) $this->get(self::ROOT.'/')->headers->get('Content-Security-Policy-Report-Only');
            $this->assertStringNotContainsString('5174', $policy);
            $this->assertStringNotContainsString(' ws:', $policy);
        } finally {
            unlink($hot);
        }
    }

    public function test_hsts_is_sent_only_in_production_over_https_when_enabled(): void
    {
        $this->production();

        config(['security.hsts_max_age' => 0]);
        $this->get(self::ROOT.'/')->assertOk()->assertHeaderMissing('Strict-Transport-Security');

        config(['security.hsts_max_age' => 300]);
        $this->get(self::ROOT.'/')->assertOk()->assertHeader('Strict-Transport-Security', 'max-age=300');
    }

    public function test_production_redirects_plain_http_get_to_https(): void
    {
        $this->production();
        config(['security.hsts_max_age' => 300]);

        $response = $this->get('http://localhost/produk?lang=en');

        $response->assertStatus(301)->assertHeaderMissing('Strict-Transport-Security');
        $this->assertSame('https://localhost/produk?lang=en', $response->headers->get('Location'));
    }

    public function test_production_does_not_redirect_http_post(): void
    {
        $this->production();

        $this->post('http://localhost/api/v1/auth/login', [])->assertStatus(419);
    }

    public function test_http_is_not_redirected_outside_production(): void
    {
        $this->get('/')->assertOk();
    }

    public function test_production_forces_https_urls(): void
    {
        $this->production();
        $this->app->getProvider(AppServiceProvider::class)->boot();

        $this->assertStringStartsWith('https://', url('/cek-pesanan'));
    }

    public function test_session_config_defaults_are_hardened_in_production(): void
    {
        $keys = ['APP_ENV', 'SESSION_SECURE_COOKIE', 'SESSION_ENCRYPT', 'SESSION_COOKIE'];
        $saved = [];
        foreach ($keys as $key) {
            $saved[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        }
        $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'production';
        putenv('APP_ENV=production');

        try {
            $session = require config_path('session.php');
        } finally {
            foreach ($saved as $key => [$server, $env, $put]) {
                unset($_SERVER[$key], $_ENV[$key]);
                putenv($key);
                if ($server !== null) {
                    $_SERVER[$key] = $server;
                }
                if ($env !== null) {
                    $_ENV[$key] = $env;
                }
                if ($put !== false) {
                    putenv("{$key}={$put}");
                }
            }
        }

        $this->assertTrue($session['secure']);
        $this->assertTrue($session['encrypt']);
        $this->assertTrue($session['http_only']);
        $this->assertSame('lax', $session['same_site']);
        $this->assertStringStartsWith('__Host-', $session['cookie']);
    }

    public function test_csrf_cookie_follows_the_secure_session_setting(): void
    {
        config(['session.secure' => true]);

        $cookie = $this->get(self::ROOT.'/sanctum/csrf-cookie')->getCookie('XSRF-TOKEN', false);

        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('lax', $cookie->getSameSite());
    }

    public function test_hardened_config_passes_every_check(): void
    {
        $this->hardenedConfig();

        $this->assertSame([], collect($this->checks())->where('status', '!=', 'ok')->keys()->all());
    }

    public function test_each_weakness_is_flagged(): void
    {
        $cases = [
            'debug' => ['app.debug' => true],
            'session_cookie' => ['session.secure' => false],
            'hsts' => ['security.hsts_max_age' => 0],
            'sandbox_keys' => ['services.midtrans.server_key' => 'SB-Mid-server-contoh'],
        ];

        foreach ($cases as $key => $override) {
            $this->hardenedConfig();
            config($override);
            $this->assertSame('bad', $this->checks()[$key]['status'], $key);
        }

        // D-205: batas login per role yang dimatikan juga kelemahan cookie sesi.
        $this->hardenedConfig();
        config(['session.enforce_limits' => false]);
        $this->assertSame('bad', $this->checks()['session_cookie']['status']);

        $this->hardenedConfig();
        config(['session.domain' => '.tuffero.com']);
        $this->assertSame('bad', $this->checks()['session_cookie']['status'], '__Host- dengan domain');

        $this->hardenedConfig();
        config(['services.biteship.key' => 'biteship_test.contoh']);
        $this->assertSame('bad', $this->checks()['sandbox_keys']['status'], 'biteship');

        $this->hardenedConfig();
        $this->assertSame('bad', $this->checks(false)['https']['status'], 'permintaan HTTP');

        $this->hardenedConfig();
        config(['app.trusted_proxies' => []]);
        $this->assertSame('warn', $this->checks()['trusted_proxies']['status']);
    }

    public function test_command_fails_on_weakness_without_printing_secrets(): void
    {
        $this->hardenedConfig();
        $this->artisan('security:check')->assertSuccessful();

        config(['services.midtrans.server_key' => 'SB-Mid-server-RAHASIA123', 'services.midtrans.is_production' => true]);
        $this->artisan('security:check')
            ->doesntExpectOutputToContain('RAHASIA123')
            ->assertFailed();
    }

    public function test_settings_page_shows_security_checks_only_in_production(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $admin->assignRole('super-admin');

        $keys = fn () => collect($this->actingAs($admin)->getJson(self::ROOT.'/api/v1/admin/system-health')->assertOk()->json('data.checks'))->pluck('key');

        $this->assertNotContains('hsts', $keys());

        $this->production();
        $this->hardenedConfig();
        $this->assertContains('hsts', $keys());
        $this->assertNotContains('config', $keys());
    }
}
