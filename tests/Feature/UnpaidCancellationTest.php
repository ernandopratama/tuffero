<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Warehouse;
use App\Services\CancellationService;
use App\Services\OrderStatusService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Pelanggan membatalkan sendiri pesanan yang belum dibayar, tanpa persetujuan (D-123, D-138 tahap 2).
 */
class UnpaidCancellationTest extends TestCase
{
    use RefreshDatabase;

    private InventoryStock $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        config(['services.midtrans.server_key' => 'SB-server', 'services.midtrans.client_key' => 'SB-client', 'services.midtrans.is_production' => false]);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        $this->stock = InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 20]);
    }

    private function order(string $phone = '081234567890', bool $withSnapToken = false): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 2])->assertOk();

        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji', 'customer_email' => 'budi@example.com', 'customer_phone' => $phone,
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt', 'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        $order = Order::where('public_ref', $ref)->firstOrFail();

        if ($withSnapToken) {
            $order->forceFill(['snap_token' => 'snap-token-1'])->save();
        }

        return $order->fresh();
    }

    private function cancel(Order $order, int $status = 200): TestResponse
    {
        return $this->withSession(["order_access.{$order->public_ref}" => true])->postJson("/api/v1/orders/{$order->public_ref}/cancel")->assertStatus($status);
    }

    private function show(Order $order): array
    {
        return $this->withSession(["order_access.{$order->public_ref}" => true])->getJson("/api/v1/orders/{$order->public_ref}")->assertOk()->json('data');
    }

    /** Status transaksi di Midtrans (satu jawaban atau urutan), lalu jawaban Expire API. */
    private function fakeMidtrans(array $status, ?array $expire = null): void
    {
        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => array_is_list($status) ? Http::sequence(array_map(fn ($body) => Http::response($body), $status)) : Http::response($status),
            'api.sandbox.midtrans.com/v2/*/expire' => $expire && array_is_list($expire) ? Http::sequence(array_map(fn ($body) => Http::response($body), $expire)) : Http::response($expire ?? ['status_code' => '412']),
        ]);
    }

    public function test_unpaid_order_is_cancelled_instantly_and_stock_is_released(): void
    {
        Http::fake();
        $order = $this->order();
        $this->assertSame(2, $this->stock->fresh()->reserved);

        $this->cancel($order)->assertJsonPath('success', true);

        $order->refresh();
        $this->assertSame(Order::CANCELLED, $order->status);
        $this->assertSame('cancelled', $order->payment_status);
        $this->assertNotNull($order->cancelled_at);
        $this->assertSame(0, $this->stock->fresh()->reserved);
        $this->assertSame(20, $this->stock->fresh()->quantity);
        $this->assertDatabaseHas('order_status_histories', ['order_id' => $order->id, 'status_type' => 'order', 'to_status' => 'cancelled', 'source' => 'customer']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.customer_cancelled']);
        Http::assertNothingSent();
    }

    public function test_no_midtrans_call_when_the_customer_never_opened_payment(): void
    {
        Http::fake();

        $this->cancel($this->order(withSnapToken: false));

        Http::assertNothingSent();
    }

    public function test_open_midtrans_transaction_is_expired_first(): void
    {
        $this->fakeMidtrans(['status_code' => '201', 'transaction_status' => 'pending', 'payment_type' => 'qris'], ['status_code' => '407', 'transaction_status' => 'expire']);
        $order = $this->order(withSnapToken: true);

        $this->cancel($order);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), "/v2/{$order->order_number}/expire") && $request->hasHeader('Authorization'));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/cancel'));
        $this->assertSame(Order::CANCELLED, $order->fresh()->status);
    }

    public function test_transaction_that_does_not_exist_at_midtrans_is_fine(): void
    {
        $this->fakeMidtrans(['status_code' => '404', 'status_message' => "Transaction doesn't exist."]);
        $order = $this->order(withSnapToken: true);

        $this->cancel($order);

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/expire'));
        $this->assertSame(Order::CANCELLED, $order->fresh()->status);
    }

    public function test_already_paid_at_midtrans_refuses_the_cancellation_and_changes_nothing(): void
    {
        $this->fakeMidtrans(['status_code' => '200', 'transaction_status' => 'settlement']);
        $order = $this->order(withSnapToken: true);

        $this->cancel($order, 422)->assertJsonPath('errors.order.0', 'already_paid');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/expire'));
        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame(2, $this->stock->fresh()->reserved);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'order.customer_cancelled']);
    }

    public function test_paid_just_before_expire_refuses_the_cancellation(): void
    {
        $this->fakeMidtrans([['status_code' => '201', 'transaction_status' => 'pending'], ['status_code' => '200', 'transaction_status' => 'settlement']]);
        $order = $this->order(withSnapToken: true);

        $this->cancel($order, 422)->assertJsonPath('errors.order.0', 'already_paid');

        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);
        $this->assertNull($order->fresh()->cancel_requested_at);
    }

    public function test_transaction_already_closed_at_midtrans_lets_the_cancellation_continue(): void
    {
        $this->fakeMidtrans(['status_code' => '407', 'transaction_status' => 'expire']);
        $order = $this->order(withSnapToken: true);

        $this->cancel($order);

        $this->assertSame(Order::CANCELLED, $order->fresh()->status);
    }

    public function test_transaction_that_stays_open_is_cancelled_in_the_background(): void
    {
        // Expire ditolak dulu, berhasil pada percobaan ulang terjadwal.
        $this->fakeMidtrans(['status_code' => '201', 'transaction_status' => 'pending'], [['status_code' => '412'], ['status_code' => '407']]);
        $order = $this->order(withSnapToken: true);

        $this->cancel($order, 202)->assertJsonPath('data.cancel_pending', true);

        $fresh = $order->fresh();
        $this->assertSame(Order::PENDING_PAYMENT, $fresh->status);
        $this->assertNotNull($fresh->cancel_requested_at);
        $this->assertSame(2, $this->stock->fresh()->reserved);
        $flags = $this->show($order);
        $this->assertTrue($flags['cancel_pending']);
        $this->assertFalse($flags['can_cancel_now']);
        $this->assertFalse($flags['can_change_method']);
        // Pembayaran baru tidak dibuka selama pembatalan menunggu.
        $this->withSession(["order_access.{$order->public_ref}" => true])->postJson("/api/v1/orders/{$order->public_ref}/payment")->assertStatus(422);

        // Jadwal tiap menit mencoba lagi; kini Midtrans menutupnya.
        $this->artisan('orders:expire')->assertSuccessful();

        $this->assertSame(Order::CANCELLED, $order->fresh()->status);
        $this->assertSame(0, $this->stock->fresh()->reserved);
        $this->assertSame(1, $order->histories()->where('status_type', 'order')->where('to_status', Order::CANCELLED)->where('source', 'customer')->count());
    }

    public function test_unreachable_midtrans_is_cancelled_in_the_background(): void
    {
        Http::fake(['api.sandbox.midtrans.com/v2/*/status' => Http::sequence()->pushFailedConnection('timeout')->push(['status_code' => '407', 'transaction_status' => 'expire'])]);
        $order = $this->order(withSnapToken: true);

        $this->cancel($order, 202);
        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);

        $this->assertSame(1, app(CancellationService::class)->retryRequested());
        $this->assertSame(Order::CANCELLED, $order->fresh()->status);
    }

    public function test_unexpected_midtrans_answer_is_cancelled_in_the_background(): void
    {
        $this->fakeMidtrans(['status_code' => '500', 'status_message' => 'Internal error']);
        $order = $this->order(withSnapToken: true);

        $this->cancel($order, 202);

        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);
        $this->assertNotNull($order->fresh()->cancel_requested_at);
    }

    public function test_change_method_expires_the_old_code_and_keeps_the_order(): void
    {
        $this->fakeMidtrans(['status_code' => '201', 'transaction_status' => 'pending', 'payment_type' => 'qris'], ['status_code' => '407']);
        $order = $this->order(withSnapToken: true);
        $this->assertTrue($this->show($order)['can_change_method']);

        $this->withSession(["order_access.{$order->public_ref}" => true])->postJson("/api/v1/orders/{$order->public_ref}/payment/reset")->assertOk();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), "/v2/{$order->order_number}/expire"));
        $fresh = $order->fresh();
        $this->assertNull($fresh->snap_token);
        $this->assertSame(1, $fresh->payment_attempt);
        $this->assertSame($order->order_number.'-2', $fresh->midtransOrderId());
        $this->assertSame(Order::PENDING_PAYMENT, $fresh->status);
        $this->assertSame(2, $this->stock->fresh()->reserved);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.payment_method_reset']);
        $this->assertFalse($this->show($order)['can_change_method'], 'Belum ada transaksi baru.');
    }

    public function test_change_method_is_refused_when_already_paid_or_without_access(): void
    {
        $this->fakeMidtrans(['status_code' => '200', 'transaction_status' => 'settlement']);
        $order = $this->order(withSnapToken: true);

        $this->flushSession();
        $this->postJson("/api/v1/orders/{$order->public_ref}/payment/reset")->assertNotFound();
        $this->withSession(["order_access.{$order->public_ref}" => true])->postJson("/api/v1/orders/{$order->public_ref}/payment/reset")
            ->assertStatus(422)->assertJsonPath('errors.order.0', 'already_paid');

        $this->assertSame('snap-token-1', $order->fresh()->snap_token);
    }

    public function test_change_method_keeps_the_token_when_no_method_was_chosen_yet(): void
    {
        $this->fakeMidtrans(['status_code' => '404']);
        $order = $this->order(withSnapToken: true);

        $this->withSession(["order_access.{$order->public_ref}" => true])->postJson("/api/v1/orders/{$order->public_ref}/payment/reset")->assertOk();

        $this->assertSame('snap-token-1', $order->fresh()->snap_token);
        $this->assertSame(0, $order->fresh()->payment_attempt);
    }

    public function test_change_method_needs_an_existing_transaction(): void
    {
        Http::fake();
        $order = $this->order();

        $this->withSession(["order_access.{$order->public_ref}" => true])->postJson("/api/v1/orders/{$order->public_ref}/payment/reset")
            ->assertStatus(422)->assertJsonPath('errors.order.0', 'not_payable');
        Http::assertNothingSent();
    }

    public function test_paid_order_cannot_use_instant_cancellation(): void
    {
        $order = $this->order();
        app(OrderStatusService::class)->markPaid($order);

        $this->cancel($order, 422)->assertJsonPath('errors.order.0', 'already_paid');

        $this->assertSame(Order::PAID, $order->fresh()->status);
        $flags = $this->show($order);
        $this->assertFalse($flags['can_cancel_now']);
        $this->assertTrue($flags['can_cancel'], 'Pesanan dibayar tetap lewat pengajuan ke CS.');
    }

    public function test_double_click_cancels_once(): void
    {
        $order = $this->order();

        $this->cancel($order);
        $this->cancel($order, 422)->assertJsonPath('errors.order.0', 'not_cancellable');

        $this->assertSame(1, $order->histories()->where('to_status', 'cancelled')->where('status_type', 'order')->count());
        $this->assertSame(20, $this->stock->fresh()->quantity);
        $this->assertSame(0, $this->stock->fresh()->reserved);
    }

    public function test_order_awaiting_review_can_be_cancelled_and_releases_stock(): void
    {
        $order = $this->order();
        $order->forceFill(['status' => Order::AWAITING_APPROVAL])->save();

        $this->cancel($order);

        $this->assertSame(Order::CANCELLED, $order->fresh()->status);
        $this->assertSame(0, $this->stock->fresh()->reserved);
    }

    public function test_access_is_required_and_other_orders_are_not_reachable(): void
    {
        $order = $this->order();
        $this->flushSession();

        $this->postJson("/api/v1/orders/{$order->public_ref}/cancel")->assertNotFound();
        $this->postJson('/api/v1/orders/'.str()->uuid().'/cancel')->assertNotFound();

        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);
    }

    public function test_open_request_is_closed_when_the_customer_cancels_directly(): void
    {
        $order = $this->order();
        // Pengajuan lama dari sebelum jalur CS untuk pesanan belum dibayar ditutup (24 Nov 2026).
        $request = $order->cancellationRequests()->create(['request_number' => 'BTL0000-000001', 'reason' => 'Salah pesan', 'channel' => 'whatsapp', 'status' => OrderCancellationRequest::SUBMITTED, 'due_at' => now()->addDays(7)]);

        $this->cancel($order);

        $request->refresh();
        $this->assertSame(OrderCancellationRequest::REJECTED, $request->status);
        $this->assertStringContainsString('dibatalkan sendiri', $request->rejection_reason);
    }

    public function test_limit_per_phone_blocks_further_instant_cancellations_without_a_cs_fallback(): void
    {
        Http::fake();
        $first = $this->order();
        $second = $this->order();
        $third = $this->order();

        $this->assertTrue($this->show($third)['can_cancel_now']);
        $this->cancel($first);
        $this->cancel($second);

        $flags = $this->show($third);
        $this->assertFalse($flags['can_cancel_now']);
        $this->assertFalse($flags['can_cancel'], 'Pesanan belum dibayar tidak lewat form pengajuan CS (24 Nov 2026).');
        $this->cancel($third, 422)->assertJsonPath('errors.order.0', 'auto_unavailable');
        $this->assertSame(Order::PENDING_PAYMENT, $third->fresh()->status);

        // Nomor lain tidak terpengaruh.
        $this->assertTrue($this->show($this->order('081299990000'))['can_cancel_now']);
    }

    public function test_limit_is_a_setting_and_old_cancellations_leave_the_window(): void
    {
        Http::fake();
        Setting::where('key', 'cancellation.auto_max_per_phone')->update(['value' => '1']);
        $first = $this->order();
        $second = $this->order();

        $this->cancel($first);
        $this->assertFalse($this->show($second)['can_cancel_now']);

        $first->histories()->update(['created_at' => now()->subDays(31)]);
        $this->assertTrue($this->show($second)['can_cancel_now'], 'Pembatalan lebih dari 30 hari lalu tidak dihitung.');
    }

    public function test_switch_off_disables_instant_cancel_without_a_cs_fallback(): void
    {
        Setting::where('key', 'cancellation.auto_unpaid_enabled')->update(['value' => '0']);
        $order = $this->order();

        $flags = $this->show($order);
        $this->assertFalse($flags['can_cancel_now']);
        $this->assertFalse($flags['can_cancel']);
        $this->cancel($order, 422)->assertJsonPath('errors.order.0', 'auto_unavailable');
        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);
    }

    public function test_instant_cancel_is_offered_only_for_unpaid_orders(): void
    {
        $order = $this->order();

        $flags = $this->show($order);
        $this->assertTrue($flags['can_cancel_now']);
        $this->assertFalse($flags['can_cancel'], 'Satu tombol saja: batal langsung, bukan formulir pengajuan.');

        $this->cancel($order);
        $flags = $this->show($order);
        $this->assertFalse($flags['can_cancel_now']);
        $this->assertFalse($flags['can_cancel']);
    }
}
