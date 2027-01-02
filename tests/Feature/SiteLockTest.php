<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\Voucher;
use App\Services\SiteLock;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class SiteLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, SettingSeeder::class]);
    }

    private function lock(string $password = 'rahasia-situs'): void
    {
        Setting::updateOrCreate(['key' => SiteLock::PASSWORD_KEY], ['value' => Hash::make($password), 'type' => 'string', 'group' => 'access', 'is_public' => false]);
        Setting::where('key', SiteLock::ENABLED_KEY)->update(['value' => '1']);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['mfa_required' => true, 'mfa_totp_confirmed_at' => now()]);
        $user->assignRole('super-admin');

        return $user;
    }

    public function test_site_is_open_while_the_lock_is_off(): void
    {
        $this->get('/')->assertOk()->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_locked_store_pages_and_store_api_need_the_password(): void
    {
        $this->lock();
        // Halaman S&K dan privasi tetap terbuka untuk reviewer app media sosial (D-248).
        $this->get('/kontak')->assertOk();

        foreach (['/', '/produk', '/masuk', '/sitemap.xml', '/tidak-ada', '/auth/google', '/index.php/produk'] as $path) {
            $this->get($path)->assertRedirect('/akses?'.http_build_query(['next' => $path]))->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }

        // Formulir dirender lewat grup web, jadi token CSRF terisi (dulu kosong dan POST gagal 419) dan tujuan awal ikut dibawa.
        $form = $this->get('/akses?next=%2Fproduk%3Fq%3Dnastar')->assertStatus(401)->assertSee('name="next" value="/produk?q=nastar"', false)->getContent();
        $this->assertMatchesRegularExpression('/name="_token" value="[^"]{20,}"/', $form);
        $this->get('/akses?next=%2F%2Fevil.test')->assertSee('name="next" value="/"', false);

        foreach (['/api/v1/catalog', '/api/v1/cart', '/api/v1/account/profile'] as $path) {
            $this->getJson($path)->assertStatus(401)->assertJsonPath('message', 'site_locked');
        }

        $this->postJson('/api/v1/checkout', [])->assertStatus(401)->assertJsonPath('message', 'site_locked');
        $this->postJson('/api/v1/auth/register/send', [])->assertStatus(401)->assertJsonPath('message', 'site_locked');
    }

    public function test_locked_visitors_go_to_the_coming_soon_page_while_the_team_keeps_access(): void
    {
        $this->lock();
        config(['security.site_lock_redirect' => 'https://comingsoon.tuffero.com']);

        foreach (['/', '/produk', '/sitemap.xml'] as $path) {
            $this->get($path)->assertStatus(302)->assertRedirect('https://comingsoon.tuffero.com')->assertHeaderMissing('X-Robots-Tag');
        }

        // Aplikasi toko (D-224) tetap terkunci, tetapi ke formulir /akses di host yang sama.
        $this->withHeader('User-Agent', 'Mozilla/5.0 TufferoApp/1.0.0')->get('/produk')->assertRedirect('/akses?next=%2Fproduk');
        $this->withHeader('User-Agent', 'Mozilla/5.0')->get('/')->assertRedirect('https://comingsoon.tuffero.com');

        $this->getJson('/api/v1/catalog')->assertStatus(401)->assertJsonPath('message', 'site_locked');
        $this->get('/akses')->assertStatus(401)->assertSee('name="password"', false);
        $this->get('/login')->assertOk();

        $cookie = $this->post('/akses', ['password' => 'rahasia-situs', 'next' => '/'])->assertRedirect('/')->getCookie(SiteLock::COOKIE, false);
        $this->withUnencryptedCookie(SiteLock::COOKIE, $cookie->getValue())->get('/')->assertOk();

        Setting::where('key', SiteLock::ENABLED_KEY)->update(['value' => '0']);
        $this->get('/')->assertOk();
    }

    public function test_admin_machine_endpoints_stay_open(): void
    {
        $this->lock();

        $this->get('/login')->assertOk();
        $this->get('/admin/pengaturan')->assertOk();
        $this->getJson('/api/v1/health')->assertOk();
        // Manifest PWA toko diambil browser tanpa cookie; start_url-nya tetap terkunci.
        Setting::where('key', 'pwa.store_enabled')->update(['value' => '1']);
        $this->get('/manifest.webmanifest')->assertOk()->assertJsonPath('start_url', '/?source=pwa');
        $this->get('/?source=pwa')->assertRedirect();
        $this->assertNotSame('site_locked', $this->postJson('/api/v1/webhooks/midtrans', [])->json('message'));
        $this->assertNotSame('site_locked', $this->postJson('/api/v1/auth/login', [])->json('message'));
        // Peringatan sesi dashboard (D-205): bila terkunci, tab admin terlempar ke Ringkasan setiap kembali aktif.
        $this->getJson('/api/v1/auth/session')->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_correct_password_unlocks_for_seven_days_and_changing_it_revokes_access(): void
    {
        $this->lock();

        $response = $this->post('/akses', ['password' => 'rahasia-situs', 'next' => '/produk?q=nastar'])->assertRedirect('/produk?q=nastar');
        $token = $response->getCookie(SiteLock::COOKIE, false)->getValue();

        $this->withUnencryptedCookie(SiteLock::COOKIE, $token)->get('/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->travel(8)->days();
        $this->withUnencryptedCookie(SiteLock::COOKIE, $token)->get('/')->assertRedirect('/akses?next=%2F');
        $this->travelBack();

        $this->lock('password-baru-1');
        $this->withUnencryptedCookie(SiteLock::COOKIE, $token)->get('/')->assertRedirect('/akses?next=%2F');
    }

    public function test_wrong_or_forged_access_is_rejected_and_throttled(): void
    {
        $this->lock();

        $this->withUnencryptedCookie(SiteLock::COOKIE, (time() + 3600).'.palsu')->get('/')->assertRedirect('/akses?next=%2F');

        for ($i = 0; $i < 5; $i++) {
            $this->post('/akses', ['password' => 'salah'])->assertStatus(422)->assertCookieMissing(SiteLock::COOKIE);
        }

        $this->post('/akses', ['password' => 'rahasia-situs'])->assertStatus(429)->assertCookieMissing(SiteLock::COOKIE);
    }

    public function test_next_never_leaves_the_site(): void
    {
        $this->lock();

        foreach (['//evil.test', 'https://evil.test', '/\\evil.test', "/\t/evil.test", '/akses', ''] as $next) {
            $this->travel(61)->seconds();
            $this->post('/akses', ['password' => 'rahasia-situs', 'next' => $next])->assertRedirect('/');
        }
    }

    public function test_only_super_admin_sets_the_password_and_the_lock_needs_one(): void
    {
        $admin = $this->superAdmin();
        $storeAdmin = User::factory()->create(['mfa_required' => true, 'mfa_totp_confirmed_at' => now()]);
        $storeAdmin->assignRole('store-admin');
        $session = fn (User $user) => $this->actingAs($user)->withSession(['mfa_verified_at' => now()->getTimestamp()]);

        $session($admin)->patchJson('/api/v1/admin/settings/'.SiteLock::ENABLED_KEY, ['value' => '1'])->assertStatus(422);

        $session($storeAdmin)->putJson('/api/v1/admin/site-lock/password', ['password' => 'rahasia-situs', 'password_confirmation' => 'rahasia-situs'])->assertForbidden();
        $session($admin)->putJson('/api/v1/admin/site-lock/password', ['password' => 'pendek', 'password_confirmation' => 'pendek'])->assertStatus(422);
        $session($admin)->putJson('/api/v1/admin/site-lock/password', ['password' => 'rahasia-situs', 'password_confirmation' => 'rahasia-situs'])->assertOk();
        $session($admin)->patchJson('/api/v1/admin/settings/'.SiteLock::ENABLED_KEY, ['value' => '1'])->assertOk();

        $index = $session($admin)->getJson('/api/v1/admin/settings')->assertOk()->assertJsonPath('data.site_lock_password_set', true);
        $this->assertStringNotContainsString(SiteLock::PASSWORD_KEY, $index->getContent());
        $this->assertStringNotContainsString(SiteLock::passwordHash(), json_encode(AuditLog::all()));
        $session($admin)->patchJson('/api/v1/admin/settings/'.SiteLock::PASSWORD_KEY, ['value' => 'x'])->assertStatus(422);
    }

    private function lockOrders(): void
    {
        $this->lock();
        Setting::where('key', SiteLock::ENABLED_KEY)->update(['value' => '0']);
        Setting::where('key', SiteLock::ORDERS_KEY)->update(['value' => '1']);
    }

    public function test_order_lock_keeps_the_store_open_but_refuses_checkout_and_voucher_claims(): void
    {
        $this->lockOrders();
        $member = User::factory()->create();
        $voucher = Voucher::create(['code' => 'BUKA10', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'is_listed' => true, 'requires_claim' => true, 'audience' => 'member']);

        foreach (['/', '/produk', '/voucher', '/keranjang', '/masuk'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->get('/checkout')->assertOk()->assertSee('Pemesanan segera dibuka')->assertDontSee('checkoutPage', false);
        $this->withUnencryptedCookie('tf-locale', 'id')->get('/keranjang')->assertSee('Segera dibuka')->assertDontSee('openVouchers', false);
        $this->getJson('/api/v1/vouchers/claimable')->assertOk()->assertJsonPath('data.vouchers.0.code', 'BUKA10');

        foreach (['/checkout', '/shipping/rates', '/vouchers/check'] as $path) {
            $this->postJson('/api/v1'.$path, ['codes' => ['BUKA10']])->assertForbidden()->assertJsonPath('message', 'orders_locked');
        }
        // Mengetik kode mengklaim voucher otomatis, jadi pemeriksaan kode ikut ditutup.
        $this->actingAs($member)->postJson('/api/v1/account/vouchers/BUKA10/claim')->assertForbidden()->assertJsonPath('message', 'orders_locked');
        $this->actingAs($member)->postJson('/api/v1/vouchers/check', ['codes' => ['BUKA10']])->assertForbidden();
        $this->assertDatabaseMissing('voucher_claims', ['voucher_id' => $voucher->id]);

        // Pesanan yang sudah ada tetap bisa dibayar: ditolak karena tidak ditemukan, bukan karena kunci.
        $this->assertNotSame('orders_locked', $this->postJson('/api/v1/orders/'.Str::uuid().'/payment')->json('message'));
    }

    public function test_order_lock_lets_the_team_order_after_entering_the_password(): void
    {
        $this->lockOrders();

        $this->get('/akses')->assertStatus(401)->assertSee('name="password"', false);
        $token = $this->post('/akses', ['password' => 'rahasia-situs', 'next' => '/checkout'])->assertRedirect('/checkout')->getCookie(SiteLock::COOKIE, false)->getValue();

        $this->withCredentials()->withUnencryptedCookie(SiteLock::COOKIE, $token);
        $this->get('/checkout')->assertOk()->assertSee('checkoutPage', false);
        $this->postJson('/api/v1/shipping/rates', [])->assertStatus(422);
        $this->postJson('/api/v1/checkout', [])->assertStatus(422);

        $this->withUnencryptedCookie(SiteLock::COOKIE, (time() + 3600).'.palsu');
        $this->postJson('/api/v1/checkout', [])->assertForbidden();
    }

    private function product(string $name, string $sku, int $price, bool $teamOnly = false): void
    {
        $product = Product::create(['name' => $name, 'slug' => Str::slug($name), 'is_published' => true, 'team_only' => $teamOnly]);
        $product->variants()->create(['sku' => $sku, 'name' => 'Standar', 'price' => $price, 'compare_at_price' => $price + 11111, 'weight_gram' => 100]);
    }

    private function enterAsTeam(): void
    {
        $token = $this->post('/akses', ['password' => 'rahasia-situs', 'next' => '/'])->getCookie(SiteLock::COOKIE, false)->getValue();
        $this->withCredentials()->withUnencryptedCookie(SiteLock::COOKIE, $token);
        // Satu proses tes memakai ulang controller beserta katalog yang sudah dihitung untuk pengunjung sebelumnya.
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
    }

    public function test_order_lock_never_sends_prices_to_visitors_but_the_team_sees_them(): void
    {
        $this->product('Nastar Rahasia', 'NAS-TOP-01', 143217);
        $pages = ['/', '/produk', '/produk/nas-top-01', '/layanan', '/api/v1/catalog', '/api/v1/cart'];
        $leaks = fn (string $path) => (bool) preg_match('/143\.?217|154\.?328/', $this->get($path)->assertOk()->getContent());

        $this->lockOrders();
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-TOP-01', 'quantity' => 2])->assertOk()
            ->assertJsonPath('data.count', 2)->assertJsonPath('data.subtotal', null)
            ->assertJsonPath('data.items.0.price', null)->assertJsonPath('data.items.0.line_total', null)->assertJsonPath('data.items.0.issue', null);
        foreach ($pages as $path) {
            $this->assertFalse($leaks($path), $path);
        }
        $this->get('/produk')->assertSee('tf-price-soon', false)->assertDontSee('name="tf-price"', false);
        $this->get('/produk/nas-top-01')->assertDontSee('"offers"', false)->assertDontSee('Stok sedang habis');

        $this->enterAsTeam();
        foreach (['/produk', '/produk/nas-top-01', '/api/v1/cart'] as $path) {
            $this->assertTrue($leaks($path), $path);
        }
    }

    public function test_team_only_products_exist_only_for_the_team(): void
    {
        $this->lock();
        Setting::where('key', SiteLock::ENABLED_KEY)->update(['value' => '0']);
        $this->product('Kue Umum', 'UMUM-01', 20000);
        $this->product('Kue Uji Tim', 'UJI-01', 15000, true);

        $this->get('/produk')->assertSee('Kue Umum')->assertDontSee('Kue Uji Tim');
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('uji-01');
        $this->get('/produk/uji-01')->assertNotFound();
        $this->getJson('/api/v1/catalog')->assertJsonCount(1, 'data.products');
        $this->postJson('/api/v1/cart/items', ['sku' => 'UJI-01', 'quantity' => 1])->assertStatus(422);

        $this->enterAsTeam();
        $this->get('/produk')->assertSee('Kue Umum')->assertSee('Kue Uji Tim');
        $this->get('/produk/uji-01')->assertOk();
        $this->postJson('/api/v1/cart/items', ['sku' => 'UJI-01', 'quantity' => 1])->assertOk()->assertJsonPath('data.count', 1);

        // Akses tim habis atau palsu: barangnya ikut hilang dari keranjang.
        $this->withUnencryptedCookie(SiteLock::COOKIE, (time() + 3600).'.palsu');
        $this->getJson('/api/v1/cart')->assertJsonPath('data.count', 0);
    }

    public function test_order_lock_needs_a_stored_password_first(): void
    {
        $session = fn () => $this->actingAs($this->superAdmin())->withSession(['mfa_verified_at' => now()->getTimestamp()]);

        $session()->patchJson('/api/v1/admin/settings/'.SiteLock::ORDERS_KEY, ['value' => '1'])->assertStatus(422);
        $this->lockOrders();
        $session()->patchJson('/api/v1/admin/settings/'.SiteLock::ORDERS_KEY, ['value' => '0'])->assertOk();
        $session()->patchJson('/api/v1/admin/settings/'.SiteLock::ORDERS_KEY, ['value' => '1'])->assertOk();
    }
}
