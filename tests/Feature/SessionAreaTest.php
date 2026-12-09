<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * D-207: sesi dashboard dan toko terpisah; /login hanya staf, /masuk hanya pelanggan.
 */
class SessionAreaTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Rahasia-Uji-123';

    private const ADMIN = ['X-Tuffero-Area' => 'admin'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        // Driver array menyimpan sesi di memori lintas permintaan; pemisahan cookie hanya terbukti dengan driver sungguhan.
        config(['session.driver' => 'database']);
    }

    private function account(?string $role = null): User
    {
        $user = User::factory()->create(['password' => Hash::make(self::PASSWORD), 'mfa_required' => false]);
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    /** Satu permintaan dari "browser" dengan cookie tertentu, tanpa sisa guard atau sesi dari permintaan sebelumnya. */
    private function browse(string $method, string $url, array $cookies = [], array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->defaultCookies = $cookies;
        $this->defaultHeaders = [];

        return $this->withCredentials()->json($method, $url, $data, $headers);
    }

    private function login(User $user, array $headers = [], array $cookies = []): TestResponse
    {
        return $this->browse('POST', '/api/v1/auth/login', $cookies, ['login' => $user->email, 'password' => self::PASSWORD], $headers);
    }

    private function cookiesFrom(TestResponse $response, string $name): array
    {
        return [$name => $response->getCookie($name)->getValue()];
    }

    public function test_staff_and_customer_stay_signed_in_side_by_side(): void
    {
        $staff = $this->account('store-admin');
        $customer = $this->account();
        [$admin, $store] = [config('session.admin_cookie'), config('session.store_cookie')];
        $this->assertNotSame($admin, $store);

        $staffLogin = $this->login($staff, self::ADMIN)->assertOk()->assertCookie($admin)->assertCookieMissing($store);
        $browser = $this->cookiesFrom($staffLogin, $admin);
        $customerLogin = $this->login($customer, [], $browser)->assertOk()->assertCookie($store)->assertCookieMissing($admin);
        $browser += $this->cookiesFrom($customerLogin, $store);

        $this->browse('GET', '/api/v1/auth/user', $browser, [], self::ADMIN)->assertOk()->assertJsonPath('data.user.email', $staff->email);
        $this->browse('GET', '/api/v1/auth/user', $browser)->assertOk()->assertJsonPath('data.user.email', $customer->email);

        // Keluar di toko tidak mengeluarkan dashboard.
        $this->browse('POST', '/api/v1/auth/logout', $browser)->assertOk();
        $this->browse('GET', '/api/v1/auth/user', $browser, [], self::ADMIN)->assertOk()->assertJsonPath('data.user.email', $staff->email);
    }

    public function test_each_login_form_rejects_the_other_kind_of_account(): void
    {
        $this->login($this->account('owner'))->assertUnauthorized();
        $this->login($this->account(), self::ADMIN)->assertUnauthorized();
    }

    public function test_staff_session_carried_in_the_store_cookie_becomes_a_guest_there(): void
    {
        $this->actingAs($this->account('owner'))->get('/masuk')->assertOk();
        $this->assertGuest('web');
    }

    public function test_each_area_gets_its_own_csrf_cookie(): void
    {
        $this->get('/login')->assertOk()->assertCookie('XSRF-TOKEN-ADMIN')->assertCookieMissing('XSRF-TOKEN');
        $this->get('/masuk')->assertOk()->assertCookie('XSRF-TOKEN')->assertCookieMissing('XSRF-TOKEN-ADMIN');
    }
}
