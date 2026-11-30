<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CancellationService;
use App\Services\DokuService;
use App\Services\OrderExpiryService;
use App\Services\PaymentGateways;
use App\Services\PaymentRefundService;
use App\Services\SalesExportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DokuPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'SK-test-secret';

    private const PAY_URL = 'https://sandbox.doku.com/checkout-link-v2/abc';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        config([
            'services.doku' => ['client_id' => 'MCH-TEST', 'secret_key' => self::SECRET, 'is_production' => false, 'payment_methods' => ['QRIS']],
            'services.midtrans' => ['server_key' => 'SB-Mid-server-test', 'client_key' => 'SB-Mid-client-test', 'is_production' => false],
        ]);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 10]);
    }

    private function switchTo(string $gateway): void
    {
        Setting::where('key', 'payment.gateway')->update(['value' => $gateway]);
    }

    private function order(): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 2])->assertOk();

        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt',
            'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        return Order::where('public_ref', $ref)->firstOrFail();
    }

    private function pay(Order $order): TestResponse
    {
        return $this->withSession(["order_access.{$order->public_ref}" => true])->postJson("/api/v1/orders/{$order->public_ref}/payment", ['amount' => 1]);
    }

    private function fakeCheckout(): void
    {
        Http::fake([
            'api-sandbox.doku.com/checkout/v1/payment' => Http::response(['response' => ['payment' => ['url' => self::PAY_URL]]]),
            'app.sandbox.midtrans.com/*' => Http::response(['token' => 'snap-123'], 201),
        ]);
    }

    private function notify(array $body, ?string $signature = null): TestResponse
    {
        $raw = json_encode($body);
        $signature ??= app(DokuService::class)->signature('req-1', '2026-11-28T08:00:00Z', '/api/v1/webhooks/doku', $raw);

        return $this->call('POST', '/api/v1/webhooks/doku', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CLIENT_ID' => 'MCH-TEST',
            'HTTP_REQUEST_ID' => 'req-1',
            'HTTP_REQUEST_TIMESTAMP' => '2026-11-28T08:00:00Z',
            'HTTP_SIGNATURE' => $signature,
        ], $raw);
    }

    private function body(Order $order, string $status = 'SUCCESS', ?int $amount = null): array
    {
        return ['order' => ['invoice_number' => $order->order_number, 'amount' => $amount ?? (int) $order->total], 'transaction' => ['status' => $status], 'channel' => ['id' => 'QRIS']];
    }

    public function test_signature_follows_doku_component_format(): void
    {
        $lines = "Client-Id:MCH-TEST\nRequest-Id:r1\nRequest-Timestamp:t1\nRequest-Target:/x";

        $this->assertSame('HMACSHA256='.base64_encode(hash_hmac('sha256', $lines, self::SECRET, true)), app(DokuService::class)->signature('r1', 't1', '/x', null));
        $this->assertSame('HMACSHA256='.base64_encode(hash_hmac('sha256', $lines."\nDigest:".base64_encode(hash('sha256', '{}', true)), self::SECRET, true)), app(DokuService::class)->signature('r1', 't1', '/x', '{}'));
    }

    public function test_default_gateway_is_midtrans(): void
    {
        $this->fakeCheckout();

        $this->pay($this->order())->assertOk()->assertJsonPath('data.gateway', 'midtrans')->assertJsonPath('data.snap_token', 'snap-123');
    }

    public function test_doku_payment_uses_database_total_is_signed_and_reused(): void
    {
        $this->fakeCheckout();
        $this->switchTo('doku');
        $order = $this->order();

        foreach ([1, 2] as $_) {
            $this->pay($order)->assertOk()->assertJsonPath('data.gateway', 'doku')->assertJsonPath('data.payment_url', self::PAY_URL);
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => $r['order']['amount'] === (int) $order->total
            && $r['customer']['phone'] === '6281234567890'
            && $r['payment']['payment_method_types'] === ['QRIS']
            && $r->header('Signature')[0] === app(DokuService::class)->signature($r->header('Request-Id')[0], $r->header('Request-Timestamp')[0], '/checkout/v1/payment', $r->body()));
        $this->assertSame('doku', $order->fresh()->payment_gateway);
    }

    public function test_foreign_payment_url_is_rejected(): void
    {
        Http::fake(['api-sandbox.doku.com/*' => Http::response(['response' => ['payment' => ['url' => 'https://evil.example/doku.com/']]])]);
        $this->switchTo('doku');
        $order = $this->order();

        $this->pay($order)->assertStatus(503);
        $this->assertNull($order->fresh()->payment_gateway);
    }

    public function test_sandbox_doku_is_disabled_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->assertFalse(app(DokuService::class)->enabled());
    }

    public function test_switching_back_keeps_existing_payment_on_its_gateway(): void
    {
        $this->fakeCheckout();
        $this->switchTo('doku');
        $order = $this->order();
        $this->pay($order)->assertOk();

        $this->switchTo('midtrans');

        $this->pay($order)->assertOk()->assertJsonPath('data.gateway', 'doku');
        // Notifikasi DOKU tetap diproses walau saklar sudah di Midtrans.
        $this->notify($this->body($order))->assertOk();
        $this->assertSame(Order::PAID, $order->fresh()->status);
    }

    public function test_forged_or_mismatched_notification_is_rejected(): void
    {
        $order = $this->order();

        $this->notify($this->body($order), 'HMACSHA256=palsu')->assertForbidden();
        $this->notify($this->body($order, 'SUCCESS', 1))->assertForbidden();

        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame(0, PaymentEvent::count());
    }

    public function test_success_pays_once_failed_does_not_and_refund_stays_manual(): void
    {
        $order = $this->order();

        $this->notify($this->body($order, 'FAILED'))->assertOk();
        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);

        $this->notify($this->body($order))->assertOk();
        $this->notify($this->body($order))->assertOk();

        $this->assertSame(Order::PAID, $order->fresh()->status);
        $this->assertSame(2, PaymentEvent::count());
        $this->assertSame('doku_qris', PaymentEvent::where('transaction_status', 'settlement')->value('payment_type'));
        $this->assertFalse(app(PaymentRefundService::class)->eligible($order->fresh()));
        $this->assertNull(app(SalesExportService::class)->fee('doku_qris', 100000));
    }

    public function test_status_check_pays_only_when_doku_says_success(): void
    {
        $this->fakeCheckout();
        $this->switchTo('doku');
        $order = $this->order();
        $this->pay($order)->assertOk();
        Http::fake(['api-sandbox.doku.com/orders/v1/status/*' => Http::response($this->body($order))]);

        $this->withSession(["order_access.{$order->public_ref}" => true])
            ->postJson("/api/v1/orders/{$order->public_ref}/payment/sync")
            ->assertOk()
            ->assertJsonPath('data.status', Order::PAID);
    }

    public function test_cancel_fails_closed_when_doku_does_not_confirm(): void
    {
        $this->fakeCheckout();
        $this->switchTo('doku');
        $order = $this->order();
        $this->pay($order)->assertOk();
        Http::fake([
            'api-sandbox.doku.com/orders/v1/status/*' => Http::response([], 404),
            'api-sandbox.doku.com/checkout/v3/cancellations' => Http::response([], 400),
        ]);

        try {
            app(CancellationService::class)->cancelUnpaid($order->fresh());
            $this->fail('Pembatalan seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(['gateway_unreachable'], $e->errors()['order']);
        }

        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);
    }

    private function dueDokuOrder(): Order
    {
        $this->fakeCheckout();
        $this->switchTo('doku');
        $order = $this->order();
        $this->pay($order)->assertOk();
        $order->fresh()->forceFill(['expires_at' => now()->subMinute()])->save();

        return $order->fresh();
    }

    public function test_expiry_pays_the_order_when_doku_says_success(): void
    {
        $order = $this->dueDokuOrder();
        Http::fake(['api-sandbox.doku.com/orders/v1/status/*' => Http::response($this->body($order))]);

        $this->assertSame(0, app(OrderExpiryService::class)->expireDue());
        $this->assertSame(Order::PAID, $order->fresh()->status);
    }

    public function test_expiry_closes_unpaid_order_confirmed_by_doku(): void
    {
        $order = $this->dueDokuOrder();
        Http::fake(['api-sandbox.doku.com/orders/v1/status/*' => Http::response(['error' => ['code' => 'data_not_found']], 404)]);

        $this->assertSame(1, app(OrderExpiryService::class)->expireDue());
        $this->assertSame(Order::EXPIRED, $order->fresh()->status);
    }

    public function test_unreachable_gateway_waits_one_hour_then_closes_and_notifies_admin(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('store-admin');
        $order = $this->dueDokuOrder();
        Http::fake(['api-sandbox.doku.com/orders/v1/status/*' => Http::response([], 500)]);

        $this->assertSame(0, app(OrderExpiryService::class)->expireDue());
        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);

        $this->travel(OrderExpiryService::GATEWAY_GRACE_MINUTES)->minutes();

        $this->assertSame(1, app(OrderExpiryService::class)->expireDue());
        $this->assertSame(Order::EXPIRED, $order->fresh()->status);
        $this->assertTrue($admin->notifications()->get()->contains(fn ($n) => $n->data['event'] === 'payment_unverified'));
    }

    public function test_cancel_refuses_paid_transaction(): void
    {
        $this->fakeCheckout();
        $this->switchTo('doku');
        $order = $this->order();
        $this->pay($order)->assertOk();
        Http::fake(['api-sandbox.doku.com/orders/v1/status/*' => Http::response($this->body($order))]);

        $this->assertSame('paid', app(DokuService::class)->cancelTransaction($order->fresh()));
        $this->assertSame('doku', PaymentGateways::for($order->fresh()));
    }
}
