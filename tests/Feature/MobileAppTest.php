<?php

namespace Tests\Feature;

use App\Models\AppDevice;
use App\Models\Setting;
use App\Models\User;
use App\Services\AppPushService;
use App\Services\SiteLock;
use Database\Seeders\RolePermissionSeeder;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Aplikasi toko Android dan iPhone tahap A (D-224): login native Google dan Apple, token push, kiriman FCM, tautan langsung,
 * dan tampilan toko di dalam aplikasi.
 */
class MobileAppTest extends TestCase
{
    use RefreshDatabase;

    private const UA = 'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 Chrome/140 Mobile Safari/537.36 TufferoApp/1.0.0';

    private const INSTALL = 'a1b2c3d4-e5f6-4789-a012-3456789abcde';

    private string $privateKey;

    private string $appleKeyPath;

    private mixed $fcmResponse = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Kunci uji palsu (tests/fixtures/mobile-app): openssl_pkey_new butuh openssl.cnf yang tidak selalu ada di Windows.
        $this->privateKey = (string) file_get_contents(base_path('tests/fixtures/mobile-app/test-rsa.pem'));
        $details = openssl_pkey_get_details(openssl_pkey_get_private($this->privateKey));
        $b64 = fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $jwks = ['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])]]];
        $this->appleKeyPath = base_path('tests/fixtures/mobile-app/test-apple.p8.pem');

        config([
            'services.google.client_id' => 'web-client.apps.googleusercontent.com',
            'services.mobile_app.google_ios_client_id' => 'ios-client.apps.googleusercontent.com',
            'services.mobile_app.ios_bundle_id' => 'com.tuffero.app',
            'services.mobile_app.apple_team_id' => 'TEAM123456',
            'services.mobile_app.apple_key_id' => 'KEY1234567',
            'services.mobile_app.apple_key_path' => $this->appleKeyPath,
        ]);

        Http::fake([
            'www.googleapis.com/oauth2/v3/certs' => Http::response($jwks),
            'appleid.apple.com/auth/keys' => Http::response($jwks),
            'appleid.apple.com/auth/token' => Http::response(['refresh_token' => 'apple-refresh-1', 'id_token' => 'x']),
            'appleid.apple.com/auth/revoke' => Http::response(),
            'fcm.googleapis.com/*' => fn () => $this->fcmResponse ?? Http::response(['name' => 'projects/p/messages/1']),
        ]);
    }

    /** @param  array<string, mixed>  $claims */
    private function token(array $claims): string
    {
        return JWT::encode($claims + ['iat' => time(), 'exp' => time() + 600], $this->privateKey, 'RS256', 'k1');
    }

    private function nonce(): string
    {
        return $this->postJson('/api/v1/auth/app/nonce')->assertOk()->json('data.nonce');
    }

    /** @param  array<string, mixed>  $override */
    private function googleToken(string $nonce, array $override = []): string
    {
        return $this->token($override + ['iss' => 'https://accounts.google.com', 'aud' => 'web-client.apps.googleusercontent.com', 'sub' => 'g-1',
            'email' => 'budi@example.com', 'email_verified' => true, 'name' => 'Budi App', 'nonce' => $nonce]);
    }

    private function staff(): User
    {
        $this->seed(RolePermissionSeeder::class);
        $staff = User::factory()->create(['email' => 'staf@example.com']);
        $staff->assignRole('customer-service');

        return $staff;
    }

    public function test_google_id_token_creates_a_customer_and_starts_a_store_session(): void
    {
        $nonce = $this->nonce();

        $this->postJson('/api/v1/auth/app/google', ['id_token' => $this->googleToken($nonce)])->assertOk()->assertJsonPath('data.redirect', '/akun');

        $user = User::where('email', 'budi@example.com')->firstOrFail();
        $this->assertSame('g-1', $user->google_id);
        $this->assertFalse($user->has_password);
        $this->assertTrue($user->roles->isEmpty());
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_ios_google_audience_is_accepted(): void
    {
        $nonce = $this->nonce();

        $this->postJson('/api/v1/auth/app/google', ['id_token' => $this->googleToken($nonce, ['aud' => 'ios-client.apps.googleusercontent.com'])])->assertOk();
    }

    public function test_google_token_is_rejected_for_wrong_audience_issuer_nonce_or_unverified_email(): void
    {
        $cases = [
            ['aud' => 'someone-else.apps.googleusercontent.com'],
            ['iss' => 'https://evil.example.com'],
            ['nonce' => 'not-the-session-nonce'],
            ['email_verified' => false],
            ['exp' => time() - 3600],
        ];

        foreach ($cases as $override) {
            $nonce = $this->nonce();
            $this->postJson('/api/v1/auth/app/google', ['id_token' => $this->googleToken($nonce, $override)])->assertStatus(401);
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertGuest('web');
    }

    public function test_google_token_without_a_session_nonce_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/app/google', ['id_token' => $this->googleToken('any')])->assertStatus(401);
    }

    public function test_the_nonce_and_the_token_are_single_use(): void
    {
        $nonce = $this->nonce();
        $token = $this->googleToken($nonce);
        $this->postJson('/api/v1/auth/app/google', ['id_token' => $token])->assertOk();

        // Nonce sudah dipakai, dan token yang sama tidak bisa diputar ulang walau nonce baru diminta.
        $this->postJson('/api/v1/auth/app/google', ['id_token' => $token])->assertStatus(401);
        $this->nonce();
        $this->postJson('/api/v1/auth/app/google', ['id_token' => $token])->assertStatus(401);
    }

    public function test_a_token_signed_with_another_key_is_rejected(): void
    {
        $nonce = $this->nonce();
        $otherPem = (string) file_get_contents(base_path('tests/fixtures/mobile-app/test-rsa-other.pem'));
        $forged = JWT::encode(['iss' => 'https://accounts.google.com', 'aud' => 'web-client.apps.googleusercontent.com', 'sub' => 'g-1', 'email' => 'budi@example.com',
            'email_verified' => true, 'nonce' => $nonce, 'iat' => time(), 'exp' => time() + 600], $otherPem, 'RS256', 'k1');

        $this->postJson('/api/v1/auth/app/google', ['id_token' => $forged])->assertStatus(401);
    }

    public function test_staff_accounts_cannot_sign_in_through_the_app(): void
    {
        $this->staff();
        $nonce = $this->nonce();

        $this->postJson('/api/v1/auth/app/google', ['id_token' => $this->googleToken($nonce, ['email' => 'staf@example.com'])])->assertStatus(401);
        $this->assertGuest('web');
    }

    public function test_apple_sign_in_links_by_verified_email_and_stores_the_refresh_token_encrypted(): void
    {
        $existing = User::factory()->create(['email' => 'ani@example.com']);
        $nonce = $this->nonce();
        $token = $this->token(['iss' => 'https://appleid.apple.com', 'aud' => 'com.tuffero.app', 'sub' => 'apple-001', 'email' => 'ani@example.com',
            'email_verified' => 'true', 'nonce' => hash('sha256', $nonce)]);

        $this->postJson('/api/v1/auth/app/apple', ['id_token' => $token, 'authorization_code' => 'code-1', 'name' => 'Ani'])->assertOk();

        $existing->refresh();
        $this->assertSame('apple-001', $existing->apple_sub);
        $this->assertSame('apple-refresh-1', $existing->apple_refresh_token);
        $this->assertNotSame('apple-refresh-1', DB::table('users')->where('id', $existing->id)->value('apple_refresh_token'));
        $this->assertAuthenticatedAs($existing, 'web');
        Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://appleid.apple.com/auth/token' && $r['client_id'] === 'com.tuffero.app' && $r['code'] === 'code-1');
    }

    public function test_apple_token_for_another_app_is_rejected(): void
    {
        $nonce = $this->nonce();
        $token = $this->token(['iss' => 'https://appleid.apple.com', 'aud' => 'com.other.app', 'sub' => 'apple-001', 'email' => 'x@privaterelay.appleid.com',
            'email_verified' => 'true', 'nonce' => hash('sha256', $nonce)]);

        $this->postJson('/api/v1/auth/app/apple', ['id_token' => $token])->assertStatus(401);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_device_registration_is_only_for_signed_in_customers(): void
    {
        $body = ['installation_id' => self::INSTALL, 'platform' => 'android', 'token' => str_repeat('t', 160)];

        $this->putJson('/api/v1/app/devices', $body)->assertUnauthorized();
        // Sesi toko tidak pernah mengenal akun staf (D-207), jadi staf ditolak sebelum sampai ke controller.
        $this->actingAs($this->staff())->putJson('/api/v1/app/devices', $body)->assertUnauthorized();
        $this->assertDatabaseCount('app_devices', 0);
    }

    public function test_device_token_is_stored_encrypted_moves_with_the_account_and_is_removed_on_logout(): void
    {
        $budi = User::factory()->create();
        $ani = User::factory()->create();
        $body = ['installation_id' => self::INSTALL, 'platform' => 'android', 'token' => str_repeat('t', 160), 'locale' => 'en', 'promo_opt_in' => true];

        $this->actingAs($budi)->putJson('/api/v1/app/devices', $body)->assertOk()->assertJsonPath('data.promo_opt_in', true);
        $this->assertNotSame($body['token'], DB::table('app_devices')->value('token'));

        // HP yang sama dipakai akun lain: baris pindah dan pilihan promo tidak ikut.
        $this->actingAs($ani)->putJson('/api/v1/app/devices', array_diff_key($body, ['promo_opt_in' => 1]))->assertOk()->assertJsonPath('data.promo_opt_in', false);
        $this->assertSame([$ani->id], AppDevice::pluck('user_id')->all());

        $this->actingAs($ani)->withHeader('X-Tuffero-Installation', self::INSTALL)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseCount('app_devices', 0);
    }

    public function test_device_validation_rejects_unknown_platform_and_bad_installation_id(): void
    {
        $this->actingAs(User::factory()->create())->putJson('/api/v1/app/devices', ['installation_id' => '../x', 'platform' => 'windows', 'token' => 'short'])
            ->assertJsonValidationErrors(['installation_id', 'platform', 'token']);
    }

    public function test_a_customer_cannot_delete_another_accounts_device(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->putJson('/api/v1/app/devices', ['installation_id' => self::INSTALL, 'platform' => 'ios', 'token' => str_repeat('t', 160)])->assertOk();

        $this->actingAs(User::factory()->create())->deleteJson('/api/v1/app/devices/'.self::INSTALL)->assertOk();
        $this->assertDatabaseCount('app_devices', 1);
    }

    private function device(User $user, bool $promo = false): AppDevice
    {
        $device = new AppDevice;
        $device->forceFill(['user_id' => $user->id, 'installation_id' => self::INSTALL, 'platform' => 'android', 'token' => 'fcm-token-1',
            'token_hash' => AppDevice::hashToken('fcm-token-1'), 'locale' => 'id', 'promo_opt_in' => $promo])->save();

        return $device;
    }

    private function enablePush(): void
    {
        $credentials = tempnam(sys_get_temp_dir(), 'fcm');
        config(['services.mobile_app.fcm_project_id' => 'tuffero-app', 'services.mobile_app.fcm_credentials' => $credentials]);
        Cache::put('fcm-access-token', 'test-access-token', 600);
        Setting::updateOrCreate(['key' => 'push.store_enabled'], ['value' => '1', 'type' => 'int', 'group' => 'pwa', 'is_public' => false]);
    }

    public function test_push_is_off_by_default_and_sends_nothing(): void
    {
        $user = User::factory()->create();
        $this->device($user);

        $this->assertSame(0, app(AppPushService::class)->send($user, 'order_shipped', ['order' => 'TF-1', 'ref' => 'JP123'], '/akun/pesanan'));
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'fcm.googleapis.com'));
    }

    public function test_push_text_comes_from_the_server_with_an_allowed_path_only(): void
    {
        $this->enablePush();
        $user = User::factory()->create();
        $this->device($user);

        $this->assertSame(1, app(AppPushService::class)->send($user, 'order_shipped', ['order' => 'TF-1', 'ref' => 'JP123'], '/akun/pesanan'));
        $this->assertSame(0, app(AppPushService::class)->send($user, 'order_shipped', ['order' => 'TF-1', 'ref' => 'JP123'], 'https://evil.example.com'));

        Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://fcm.googleapis.com/v1/projects/tuffero-app/messages:send'
            && $r->hasHeader('Authorization', 'Bearer test-access-token')
            && $r['message']['fid'] === 'fcm-token-1'
            && $r['message']['notification']['title'] === 'Pesanan TF-1 sudah dikirim, nomor resi JP123'
            && $r['message']['data'] === ['path' => '/akun/pesanan']);
    }

    public function test_push_skips_staff_and_promo_goes_only_to_opted_in_devices(): void
    {
        $this->enablePush();
        $user = User::factory()->create();
        $this->device($user, promo: false);

        $this->assertSame(0, app(AppPushService::class)->send($user, 'order_shipped', ['order' => 'TF-1', 'ref' => 'X'], '/promo', promo: true));
        $this->assertSame(0, app(AppPushService::class)->send($this->staff(), 'order_shipped', ['order' => 'TF-1', 'ref' => 'X'], '/akun/pesanan'));
    }

    public function test_a_token_rejected_by_fcm_is_deleted(): void
    {
        $this->enablePush();
        $this->fcmResponse = Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404);
        $user = User::factory()->create();
        $this->device($user);

        $this->assertSame(0, app(AppPushService::class)->send($user, 'order_shipped', ['order' => 'TF-1', 'ref' => 'X'], '/akun/pesanan'));
        $this->assertDatabaseCount('app_devices', 0);
    }

    public function test_app_link_files_follow_config_and_stay_open_behind_the_site_lock(): void
    {
        $this->get('/.well-known/assetlinks.json')->assertOk()->assertExactJson([]);

        config(['services.mobile_app.android_sha256' => ['AA:BB']]);
        Setting::updateOrCreate(['key' => SiteLock::ENABLED_KEY], ['value' => '1', 'type' => 'int', 'group' => 'access', 'is_public' => false]);

        $this->get('/.well-known/assetlinks.json')->assertOk()
            ->assertJsonPath('0.target.package_name', 'com.tuffero.app')
            ->assertJsonPath('0.target.sha256_cert_fingerprints', ['AA:BB']);
        $this->get('/.well-known/apple-app-site-association')->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('applinks.details.0.appIDs', ['TEAM123456.com.tuffero.app'])
            ->assertJsonPath('applinks.details.0.components.0', ['/' => '/admin*', 'exclude' => true]);
    }

    public function test_store_pages_inside_the_app_carry_the_app_flag_and_never_the_pwa_manifest(): void
    {
        Setting::updateOrCreate(['key' => 'pwa.store_enabled'], ['value' => '1', 'type' => 'int', 'group' => 'pwa', 'is_public' => false]);
        $user = User::factory()->create();

        $this->actingAs($user)->withHeader('User-Agent', self::UA)->get('/akun')->assertOk()
            ->assertSee('tf-in-app', false)->assertSee('x-data="appPush"', false)
            ->assertDontSee('/manifest.webmanifest', false)->assertDontSee('x-data="installApp"', false);

        $this->withHeader('User-Agent', 'Mozilla/5.0')->get('/akun')->assertOk()->assertDontSee('tf-in-app', false)->assertDontSee('x-data="appPush"', false);
    }
}
