<?php

namespace Tests\Feature;

use App\Models\CartSnapshot;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\SiteVisit;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\WeeklyVisitorReport;
use App\Services\OrderStatusService;
use App\Services\VisitorReport;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Statistik pengunjung tanpa cookie (D-184). */
class VisitorStatsTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 10]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now(), 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function guestOrder(): Order
    {
        $this->withHeader('User-Agent', self::PHONE_UA)->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 1])->assertOk();

        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt',
            'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        return Order::where('public_ref', $ref)->firstOrFail();
    }

    public function test_page_view_is_recorded_without_ip_or_query(): void
    {
        $this->withHeaders(['User-Agent' => self::PHONE_UA, 'Referer' => 'https://www.instagram.com/tuffero'])
            ->get('/?utm_source=Instagram&utm_campaign=promo-des&token=rahasia')->assertOk();

        $visit = SiteVisit::sole();
        $this->assertSame(['page', 'home', '/', 'instagram', 'instagram.com', 'instagram', 'promo-des', 'mobile', 'id'],
            [$visit->type, $visit->kind, $visit->path, $visit->source, $visit->referrer_host, $visit->utm_source, $visit->utm_campaign, $visit->device, $visit->locale]);
        $this->assertSame(16, strlen($visit->visitor));
        $this->assertStringNotContainsString('127.0.0.1', json_encode($visit->getAttributes()));
        $this->assertStringNotContainsString('rahasia', json_encode($visit->getAttributes()));
        $this->assertSame([], array_filter(array_keys($this->app['cookie']->getQueuedCookies()), fn ($c) => str_contains((string) $c, 'visit')));
    }

    public function test_same_visitor_same_day_shares_one_hash_and_404_is_recorded(): void
    {
        $this->withHeader('User-Agent', self::PHONE_UA)->get('/')->assertOk();
        $this->withHeader('User-Agent', self::PHONE_UA)->get('/halaman-yang-tidak-ada')->assertNotFound();

        $this->assertSame(1, SiteVisit::distinct()->count('visitor'));
        $missing = SiteVisit::where('status', 404)->sole();
        $this->assertSame(['missing', '/halaman-yang-tidak-ada'], [$missing->kind, $missing->path]);
    }

    public function test_bots_staff_and_prefetch_are_not_counted(): void
    {
        $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')->get('/')->assertOk();
        $this->withHeaders(['User-Agent' => self::PHONE_UA, 'Sec-Purpose' => 'prefetch'])->get('/')->assertOk();
        $this->actingAs($this->staff('store-admin'))->withHeader('User-Agent', self::PHONE_UA)->get('/')->assertOk();

        $this->assertSame(0, SiteVisit::count());
        $this->assertSame(1, (int) DB::table('site_visit_daily')->where('metric', 'bot')->where('dim', 'Googlebot')->value('value'));
    }

    public function test_funnel_counts_cart_order_and_paid(): void
    {
        $this->withHeader('User-Agent', self::PHONE_UA)->get('/')->assertOk();
        $order = $this->guestOrder();
        app(OrderStatusService::class)->markPaid($order);

        $this->assertSame(1, SiteVisit::where('type', 'cart_add')->count());
        $this->assertSame($order->id, SiteVisit::where('type', 'order')->value('order_id'));

        $funnel = collect(app(VisitorReport::class)->report(now('Asia/Jakarta')->toDateString(), now('Asia/Jakarta')->toDateString(), false)['funnel'])->pluck('value', 'key');
        $this->assertSame(1, $funnel['visitors']);
        $this->assertSame(1, $funnel['f_cart']);
        $this->assertSame(1, $funnel['f_order']);
        $this->assertSame(1, $funnel['f_paid']);
    }

    public function test_member_cart_is_snapshotted_and_guest_cart_is_not(): void
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 1])->assertOk();
        $this->assertSame(0, CartSnapshot::count());

        $customer = User::factory()->create(['is_active' => true]);
        $this->actingAs($customer)->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 2])->assertOk();

        $snapshot = CartSnapshot::sole();
        $this->assertSame([$customer->id, 3, 150000], [$snapshot->user_id, $snapshot->item_count, (int) $snapshot->value]);
        $this->assertSame('Nastar Standar', $snapshot->items[0]['name']);

        $this->actingAs($customer)->deleteJson('/api/v1/cart/items/NAS-01')->assertOk();
        $this->assertSame(0, CartSnapshot::count());
    }

    public function test_rate_limit_hits_are_counted_per_day_limiter_and_ip(): void
    {
        Route::middleware('throttle:1,1')->get('/_tes-batas', fn () => 'ok');

        $this->get('/_tes-batas')->assertOk();
        $this->get('/_tes-batas')->assertStatus(429);
        $this->get('/_tes-batas')->assertStatus(429);

        $row = DB::table('rate_limit_hits')->sole();
        $this->assertSame(['/_tes-batas', '127.0.0.1', 2], [$row->limiter, $row->ip, (int) $row->hits]);
    }

    public function test_only_visitor_roles_can_open_the_report_and_ip_is_masked_for_non_super_admin(): void
    {
        DB::table('rate_limit_hits')->insert(['date' => now('Asia/Jakarta')->toDateString(), 'limiter' => 'login', 'ip' => '103.21.44.9', 'hits' => 5, 'last_at' => now()]);

        $this->actingAs($this->staff('marketing'))->getJson('/api/v1/admin/visitors')->assertForbidden();
        $this->actingAs($this->staff('customer-service'))->getJson('/api/v1/admin/visitors')->assertForbidden();

        $this->actingAs($this->staff('owner'))->getJson('/api/v1/admin/visitors')->assertOk()
            ->assertJsonPath('data.rate_limits.0.ip', '103.21.x.x')->assertJsonPath('data.ip_masked', true);
        $this->actingAs($this->staff('store-admin'))->getJson('/api/v1/admin/visitors')->assertOk()
            ->assertJsonPath('data.rate_limits.0.ip', '103.21.x.x');
        $this->actingAs($this->staff('super-admin'))->getJson('/api/v1/admin/visitors')->assertOk()
            ->assertJsonPath('data.rate_limits.0.ip', '103.21.44.9');

        $this->actingAs($this->staff('owner'))->getJson('/api/v1/admin/visitors?from=2024-01-01&to='.now('Asia/Jakarta')->toDateString())->assertStatus(422);
        $this->actingAs($this->staff('owner'))->getJson('/api/v1/admin/visitors?to=2999-01-01')->assertJsonValidationErrors('to');
    }

    public function test_rollup_is_repeatable_and_prunes_old_raw_visits(): void
    {
        $yesterday = now('Asia/Jakarta')->subDay()->setTime(12, 0)->utc();
        foreach (['aaaaaaaaaaaaaaaa', 'aaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbb'] as $visitor) {
            SiteVisit::create(['visitor' => $visitor, 'type' => 'page', 'kind' => 'home', 'path' => '/', 'status' => 200, 'source' => 'direct', 'device' => 'mobile', 'created_at' => $yesterday]);
        }
        SiteVisit::create(['visitor' => 'cccccccccccccccc', 'type' => 'page', 'kind' => 'home', 'path' => '/', 'status' => 200, 'created_at' => now()->subDays(91)]);

        $this->artisan('visitors:rollup')->assertSuccessful();
        $this->artisan('visitors:rollup')->assertSuccessful();

        $day = now('Asia/Jakarta')->subDay()->toDateString();
        $value = fn (string $metric) => (int) DB::table('site_visit_daily')->where('date', $day)->where('metric', $metric)->sum('value');
        $this->assertSame(2, $value('visitors'));
        $this->assertSame(3, $value('pageviews'));
        $this->assertSame(3, SiteVisit::count());
    }

    public function test_weekly_report_goes_to_super_admin_owner_and_store_admin_only(): void
    {
        Notification::fake();
        $recipients = [$this->staff('super-admin'), $this->staff('owner'), $this->staff('store-admin')];
        $marketing = $this->staff('marketing');

        $this->artisan('visitors:weekly-report')->assertSuccessful();

        Notification::assertSentTo($recipients, WeeklyVisitorReport::class);
        Notification::assertNotSentTo($marketing, WeeklyVisitorReport::class);
    }
}
