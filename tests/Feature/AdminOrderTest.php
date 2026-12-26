<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\OrderCancellationRequest as Request;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\Refund;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderStatusService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminOrderTest extends TestCase
{
    use RefreshDatabase;

    private InventoryStock $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        $this->stock = InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 10]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function order(int $quantity = 2): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => $quantity])->assertOk();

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

    private function paidOrder(int $quantity = 2): Order
    {
        return app(OrderStatusService::class)->markPaid($this->order($quantity));
    }

    private function cancellation(Order $order): Request
    {
        $this->withSession(["order_access.{$order->public_ref}" => true])
            ->postJson("/api/v1/orders/{$order->public_ref}/cancellation", ['order_number' => $order->order_number, 'contact' => $order->customer_phone, 'reason_code' => 'changed_mind', 'reason' => 'Salah pesan'])
            ->assertCreated();

        return Request::latest('id')->firstOrFail();
    }

    private function act(string $role, string $path, array $body = [], int $status = 200): void
    {
        $this->actingAs($this->staff($role))->postJson("/api/v1/admin/{$path}", $body)->assertStatus($status);
    }

    private function refund(Order $order, string $status, array $extra = []): Refund
    {
        return Refund::create([
            'public_ref' => (string) str()->uuid(), 'refund_number' => sprintf('RF2612-%06d', Refund::count() + 1), 'order_id' => $order->id, 'idempotency_key' => str()->random(32),
            'requester_email' => 'budi@example.com', 'contact_preference' => 'whatsapp', 'reason_type' => 'damaged', 'description' => 'Keterangan rahasia', 'requested_amount' => 43210,
            'terms_version' => 'v1', 'terms_accepted_at' => now(), 'status' => $status, 'due_at' => now()->addDays(7), ...$extra,
        ]);
    }

    private function goodsBack(Refund $refund, ?string $condition): void
    {
        $refund->returnShipment()->create(['courier_code' => 'jnt', 'service_code' => 'ez', 'courier_label' => 'J&T', 'fee' => 7000, 'payer' => 'store', 'weight_gram' => 500, 'pickup_address' => ['street' => 'Jl. Uji 1'], 'received_condition' => $condition]);
    }

    /** @return array<string, array{array<string, mixed>|null, string|null, array<string, mixed>|null}> */
    public static function refundBadgeProvider(): array
    {
        $badge = fn (string $status, ?string $goods = null, string $choice = 'refund', ?string $method = null) => compact('status', 'choice', 'method', 'goods');

        return [
            'tanpa pengajuan' => [null, null, null],
            'diajukan' => [['status' => 'submitted', 'goods_back_required' => true], null, $badge('submitted')],
            'menunggu video' => [['status' => 'awaiting_evidence'], null, $badge('awaiting_evidence')],
            'menunggu keputusan' => [['status' => 'under_review'], null, $badge('under_review')],
            'disetujui tanpa kirim balik' => [['status' => 'approved'], null, $badge('approved')],
            'barang wajib kembali tanpa resi Tuffero' => [['status' => 'approved', 'goods_back_required' => true], null, $badge('approved', 'waiting')],
            'menunggu barang' => [['status' => 'approved'], '', $badge('approved', 'waiting')],
            'barang sesuai' => [['status' => 'approved', 'customer_choice' => 'resend'], 'good', $badge('approved', 'received', 'resend')],
            'barang bermasalah' => [['status' => 'approved'], 'problem', $badge('approved', 'problem')],
            'selesai dengan voucher' => [['status' => 'refunded', 'customer_choice' => 'voucher', 'refund_method' => 'voucher'], 'good', $badge('refunded', null, 'voucher', 'voucher')],
            'ditolak' => [['status' => 'rejected'], null, $badge('rejected')],
            'dibatalkan' => [['status' => 'cancelled'], null, null],
        ];
    }

    #[DataProvider('refundBadgeProvider')]
    public function test_order_list_carries_the_refund_badge(?array $refund, ?string $condition, ?array $expected): void
    {
        $order = $this->paidOrder();

        if ($refund) {
            $created = $this->refund($order, $refund['status'], $refund);
            if ($condition !== null) {
                $this->goodsBack($created, $condition ?: null);
            }
        }

        $response = $this->actingAs($this->staff('customer-service'))->getJson('/api/v1/admin/orders')->assertOk();
        $this->assertEquals($expected ? ['number' => 'RF2612-000001', ...$expected, 'others' => 0] : null, $response->json('data.items.0.refund'));
        // Tanpa data pribadi, alasan, atau nominal pengajuan.
        foreach (['Keterangan rahasia', '43210', 'budi@example.com'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
    }

    public function test_the_newest_active_request_wins_and_the_filter_matches_the_tab_counts(): void
    {
        $many = $this->paidOrder(1);
        $this->refund($many, 'submitted');
        $active = $this->refund($many, 'under_review');
        $this->refund($many, 'rejected');
        $this->refund($many, 'cancelled');
        $closed = $this->paidOrder(1);
        $this->refund($closed, 'rejected');
        $latest = $this->refund($closed, 'refunded');
        $cancelled = $this->paidOrder(1);
        $this->refund($cancelled, 'cancelled');
        $this->paidOrder(1);

        $list = fn (string $query) => $this->actingAs($this->staff('store-admin'))->getJson('/api/v1/admin/orders'.$query)->assertOk();
        $items = collect($list('')->assertJsonPath('data.meta.counts.all', 4)->json('data.items'))->keyBy('order_number');
        $this->assertSame([$active->refund_number, 2], [$items[$many->order_number]['refund']['number'], $items[$many->order_number]['refund']['others']]);
        $this->assertSame([$latest->refund_number, 1], [$items[$closed->order_number]['refund']['number'], $items[$closed->order_number]['refund']['others']]);

        $running = $list('?refund=active')->assertJsonPath('data.meta.counts.all', 1)->assertJsonPath('data.meta.counts.to_ship', 1);
        $this->assertSame([$many->order_number], array_column($running->json('data.items'), 'order_number'));
        $all = $list('?refund=all')->assertJsonPath('data.meta.counts.all', 2);
        $this->assertSame([$closed->order_number, $many->order_number], array_column($all->json('data.items'), 'order_number'));
        $list('?refund=ngawur')->assertJsonPath('data.meta.total', 4);
    }

    public function test_without_refund_permission_the_badge_is_not_sent_and_the_filter_is_ignored(): void
    {
        $this->refund($this->paidOrder(1), 'submitted');
        $this->paidOrder(1);
        $viewer = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $viewer->assignRole(tap(Role::create(['name' => 'lihat-pesanan', 'guard_name' => 'web']))->givePermissionTo('orders.view'));

        $response = $this->actingAs($viewer)->getJson('/api/v1/admin/orders?refund=active')->assertOk()->assertJsonPath('data.meta.total', 2);
        $this->assertArrayNotHasKey('refund', $response->json('data.items.0'));
        $this->assertArrayNotHasKey('refund', $response->json('data.items.1'));
        $this->assertStringNotContainsString('RF2612-', $response->getContent());

        foreach (['super-admin', 'owner', 'store-admin', 'customer-service'] as $role) {
            $this->assertArrayHasKey('refund', $this->actingAs($this->staff($role))->getJson('/api/v1/admin/orders')->assertOk()->json('data.items.0'), $role);
        }
    }

    public function test_refund_badges_do_not_add_queries_per_row(): void
    {
        $user = $this->staff('customer-service');
        $count = function () use ($user): int {
            $this->actingAs($user)->getJson('/api/v1/admin/orders')->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user)->getJson('/api/v1/admin/orders')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $add = fn () => $this->goodsBack($this->refund($this->paidOrder(1), 'approved'), null);

        $add();
        $one = $count();
        $add();
        $add();
        $add();
        $this->assertSame($one, $count());
    }

    /** @return array<string, array{string, string, int}> */
    public static function readAccessProvider(): array
    {
        return [
            'admin toko pesanan' => ['store-admin', 'orders', 200],
            'cs pesanan' => ['customer-service', 'orders', 200],
            'pemilik pesanan' => ['owner', 'orders', 200],
            'gudang bukan pesanan penuh' => ['warehouse', 'orders', 403],
            'marketing bukan pesanan' => ['marketing', 'orders', 403],
            'gudang pengemasan' => ['warehouse', 'fulfillment', 200],
            'admin toko pengemasan (D-134)' => ['store-admin', 'fulfillment', 200],
            'cs bukan pengemasan' => ['customer-service', 'fulfillment', 403],
            'gudang pengiriman' => ['warehouse', 'shipments', 200],
            'cs lihat pengiriman' => ['customer-service', 'shipments', 200],
            'pemilik lihat pengiriman' => ['owner', 'shipments', 200],
            'marketing bukan pengiriman' => ['marketing', 'shipments', 403],
            'admin toko pembayaran' => ['store-admin', 'payments', 200],
            'pemilik pembayaran' => ['owner', 'payments', 200],
            'gudang bukan pembayaran' => ['warehouse', 'payments', 403],
            'cs lihat pembayaran' => ['customer-service', 'payments', 200],
            'marketing bukan pembayaran' => ['marketing', 'payments', 403],
            'cs pembatalan' => ['customer-service', 'cancellations', 200],
            'pemilik pembatalan' => ['owner', 'cancellations', 200],
            'gudang bukan pembatalan' => ['warehouse', 'cancellations', 403],
        ];
    }

    #[DataProvider('readAccessProvider')]
    public function test_read_access(string $role, string $path, int $status): void
    {
        $this->actingAs($this->staff($role))->getJson("/api/v1/admin/{$path}")->assertStatus($status);
    }

    public function test_fulfillment_hides_price_payment_and_email(): void
    {
        $this->paidOrder();

        $response = $this->actingAs($this->staff('warehouse'))->getJson('/api/v1/admin/fulfillment')
            ->assertOk()
            ->assertJsonPath('data.items.0.shipping_address.recipient', 'Budi Uji')
            ->assertJsonPath('data.items.0.items.0.quantity', 2);

        foreach (['subtotal', 'shipping_fee', '"total":100', 'unit_price', 'line_total', 'payment_status', 'budi@example.com'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $response->getContent());
        }
    }

    public function test_unpaid_order_is_not_in_fulfillment(): void
    {
        $this->order();

        $this->actingAs($this->staff('warehouse'))->getJson('/api/v1/admin/fulfillment')->assertJsonPath('data.meta.total', 0);
    }

    public function test_payment_list_filters_by_status_and_searches_order_number(): void
    {
        $paid = $this->paidOrder();
        $this->order();
        $staff = $this->staff('store-admin');

        $this->actingAs($staff)->getJson('/api/v1/admin/payments?payment_status=paid')
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.order_number', $paid->order_number);
        $this->actingAs($staff)->getJson("/api/v1/admin/payments?search={$paid->order_number}")->assertJsonPath('data.meta.total', 1);
    }

    public function test_payment_list_has_no_customer_data_and_no_write_route(): void
    {
        $order = $this->paidOrder();

        $response = $this->actingAs($this->staff('store-admin'))->getJson('/api/v1/admin/payments')->assertJsonPath('data.items.0.payment_status', 'paid');

        $this->assertStringNotContainsString('Budi', $response->getContent());
        $this->postJson("/api/v1/admin/orders/{$order->public_ref}/pay")->assertStatus(405);
        $this->patchJson("/api/v1/admin/orders/{$order->public_ref}", ['payment_status' => 'paid', 'status' => 'paid'])->assertStatus(405);
    }

    public function test_mark_paid_consumes_stock_once_and_ignores_other_status(): void
    {
        $order = $this->order();
        $service = app(OrderStatusService::class);

        $service->markPaid($order);
        $service->markPaid($order);

        $this->stock->refresh();
        $this->assertSame(8, $this->stock->quantity);
        $this->assertSame(0, $this->stock->reserved);
        $this->assertSame('consumed', $order->reservations()->value('status'));
        $this->assertSame(1, $this->stock->movements()->where('type', 'sale')->count());
    }

    public function test_expired_order_cannot_become_paid(): void
    {
        $order = $this->order();
        $order->forceFill(['status' => Order::EXPIRED])->save();

        $this->assertSame(Order::EXPIRED, app(OrderStatusService::class)->markPaid($order)->status);
    }

    public function test_order_list_and_detail_show_biteship_shipment_status(): void
    {
        $order = $this->paidOrder();
        $order->shipment()->create(['provider' => 'biteship', 'provider_order_id' => 'bt-1', 'courier_code' => 'sicepat', 'service_code' => 'reg', 'waybill_id' => 'WYB-1', 'status' => 'picked', 'shipping_fee' => 12000]);
        $manual = $this->paidOrder();
        $manual->shipment()->create(['provider' => 'manual', 'courier_code' => 'jnt', 'service_code' => 'ez', 'waybill_id' => 'JT1', 'status' => 'shipped', 'shipping_fee' => 12000]);
        $this->actingAs($this->staff('store-admin'));

        $rows = collect($this->getJson('/api/v1/admin/orders')->assertOk()->json('data.items'));
        $this->assertSame('picked', $rows->firstWhere('id', $order->public_ref)['carrier_status']);
        $this->assertNull($rows->firstWhere('id', $manual->public_ref)['carrier_status']);

        $this->getJson("/api/v1/admin/orders/{$order->public_ref}")
            ->assertOk()
            ->assertJsonPath('data.shipment.provider', 'biteship')
            ->assertJsonPath('data.shipment.status', 'picked')
            ->assertJsonPath('data.waybill_id', 'WYB-1');
    }

    public function test_full_status_flow_with_history(): void
    {
        $order = $this->paidOrder();
        $user = $this->staff('store-admin');
        $this->actingAs($user);

        $this->postJson("/api/v1/admin/orders/{$order->public_ref}/ship", ['waybill_id' => 'JT123'])->assertUnprocessable();
        $this->postJson("/api/v1/admin/orders/{$order->public_ref}/complete")->assertUnprocessable();

        $this->postJson("/api/v1/admin/orders/{$order->public_ref}/process")->assertOk();
        $this->postJson("/api/v1/admin/orders/{$order->public_ref}/process")->assertUnprocessable();
        $this->postJson("/api/v1/admin/orders/{$order->public_ref}/ship", ['waybill_id' => 'JT123'])->assertOk();
        $this->postJson("/api/v1/admin/orders/{$order->public_ref}/ship", ['waybill_id' => 'JT124'])->assertOk();
        $this->postJson("/api/v1/admin/orders/{$order->public_ref}/complete")->assertOk();

        $order->refresh();
        $this->assertSame(Order::COMPLETED, $order->status);
        $this->assertSame('delivered', $order->shipping_status);
        $this->assertSame('JT124', $order->shipment->waybill_id);
        $this->assertSame('manual', $order->shipment->provider);
        $this->assertSame($user->id, $order->histories()->where('to_status', Order::SHIPPED)->value('actor_user_id'));
        $this->assertSame(1, AuditLog::where('action', 'shipment.waybill_corrected')->count());
    }

    public function test_unpaid_order_cannot_be_processed(): void
    {
        $order = $this->order();

        $this->actingAs($this->staff('store-admin'))->postJson("/api/v1/admin/orders/{$order->public_ref}/process")->assertUnprocessable();
    }

    /** @return array<string, array{string, string}> */
    public static function writeForbiddenProvider(): array
    {
        return [
            'cs proses' => ['customer-service', 'process'],
            'pemilik proses' => ['owner', 'process'],
            'marketing proses' => ['marketing', 'process'],
            'cs resi' => ['customer-service', 'ship'],
            'pemilik resi' => ['owner', 'ship'],
            'pemilik selesai' => ['owner', 'complete'],
        ];
    }

    #[DataProvider('writeForbiddenProvider')]
    public function test_write_forbidden(string $role, string $action): void
    {
        $order = $this->paidOrder();

        $this->actingAs($this->staff($role))->postJson("/api/v1/admin/orders/{$order->public_ref}/{$action}", ['waybill_id' => 'X1'])->assertForbidden();
    }

    public function test_waybill_format_is_validated(): void
    {
        $order = $this->paidOrder();

        $this->actingAs($this->staff('warehouse'))->postJson("/api/v1/admin/orders/{$order->public_ref}/ship", ['waybill_id' => '<script>'])->assertUnprocessable();
    }

    public function test_customer_request_requires_access_and_contact_message_has_only_request_number(): void
    {
        $order = $this->paidOrder();
        $this->flushSession();

        $this->postJson("/api/v1/orders/{$order->public_ref}/cancellation", ['order_number' => $order->order_number, 'contact' => $order->customer_phone, 'reason_code' => 'changed_mind', 'reason' => 'x'])->assertNotFound();

        $contact = $this->withSession(["order_access.{$order->public_ref}" => true])
            ->postJson("/api/v1/orders/{$order->public_ref}/cancellation", ['order_number' => $order->order_number, 'contact' => $order->customer_phone, 'reason_code' => 'changed_mind', 'reason' => 'Salah pesan'])
            ->assertCreated()
            ->json('data.contact');

        $this->assertStringContainsString($order->order_number, $contact['chat']);
        $this->assertStringNotContainsString('Budi', urldecode(implode($contact)));
        $this->assertStringNotContainsString('budi@example.com', urldecode(implode($contact)));

        $this->postJson("/api/v1/orders/{$order->public_ref}/cancellation", ['order_number' => $order->order_number, 'contact' => $order->customer_email, 'reason_code' => 'changed_mind', 'reason' => 'Lagi'])->assertUnprocessable();
        $this->getJson("/api/v1/orders/{$order->public_ref}")->assertJsonPath('data.can_cancel', false);
    }

    public function test_shipped_order_cannot_request_cancellation(): void
    {
        $order = $this->paidOrder();
        $order->forceFill(['status' => Order::SHIPPED])->save();

        $this->withSession(["order_access.{$order->public_ref}" => true])
            ->postJson("/api/v1/orders/{$order->public_ref}/cancellation", ['order_number' => $order->order_number, 'contact' => $order->customer_email, 'reason_code' => 'changed_mind', 'reason' => 'x'])
            ->assertUnprocessable();
    }

    public function test_unpaid_cancellation_finishes_at_store_approval_and_releases_stock(): void
    {
        $order = $this->order();
        // Pengajuan lama untuk pesanan belum dibayar (jalur ini ditutup 24 Nov 2026) tetap bisa diselesaikan admin.
        $request = $order->cancellationRequests()->create(['request_number' => 'BTL0000-000001', 'reason' => 'Salah pesan', 'channel' => 'whatsapp', 'status' => Request::SUBMITTED, 'due_at' => now()->addDays(7)]);

        $this->assertSame(2, $this->stock->fresh()->reserved);

        $this->act('store-admin', "cancellations/{$request->public_id}/approve", [], 422);
        $this->act('customer-service', "cancellations/{$request->public_id}/validate");
        $this->act('store-admin', "cancellations/{$request->public_id}/approve");

        $this->assertSame(Request::APPROVED, $request->fresh()->status);
        $this->assertSame(Order::CANCELLED, $order->fresh()->status);
        $this->assertSame('cancelled', $order->fresh()->payment_status);
        $this->assertSame(0, $this->stock->fresh()->reserved);
        $this->assertSame(10, $this->stock->fresh()->quantity);
    }

    public function test_paid_cancellation_finishes_at_store_approval_and_returns_stock(): void
    {
        $order = $this->paidOrder();
        $request = $this->cancellation($order);

        $this->act('customer-service', "cancellations/{$request->public_id}/validate");
        $this->assertSame(8, $this->stock->fresh()->quantity);
        $this->act('store-admin', "cancellations/{$request->public_id}/approve");

        $order->refresh();
        $this->assertSame(Request::APPROVED, $request->fresh()->status);
        $this->assertSame(Order::CANCELLED, $order->status);
        $this->assertSame('refund_pending', $order->payment_status);
        $this->assertSame(10, $this->stock->fresh()->quantity);
        $this->assertSame('return', $this->stock->movements()->latest('id')->value('type'));

        $this->act('store-admin', "cancellations/{$request->public_id}/refunded");

        $this->assertSame(Order::REFUNDED, $order->fresh()->status);
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertSame(Request::REFUNDED, $request->fresh()->status);
    }

    public function test_owner_can_see_cancellations_but_cannot_act_on_them(): void
    {
        $request = $this->cancellation($this->paidOrder());
        $this->act('customer-service', "cancellations/{$request->public_id}/validate");

        $owner = $this->staff('owner');
        $this->actingAs($owner)->getJson('/api/v1/admin/cancellations')->assertOk()->assertJsonPath('data.items.0.request_number', $request->request_number);

        foreach (['validate', 'approve', 'reject', 'courier-cancel', 'refunded'] as $action) {
            $this->actingAs($owner)->postJson("/api/v1/admin/cancellations/{$request->public_id}/{$action}", ['reason' => 'x'])->assertForbidden();
        }
        $this->assertFalse($owner->can('orders.cancel_final'), 'Izin ACC Pemilik sudah dihapus (D-123).');
        $this->assertNotContains('api/v1/admin/cancellations/{cancellation}/final-approve', collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->all(), 'Rute ACC Pemilik sudah dihapus.');
        $this->assertSame(Request::VALIDATED, $request->fresh()->status);
    }

    /** @return array<string, array{string, string}> */
    public static function approvalForbiddenProvider(): array
    {
        return [
            'admin toko validasi' => ['store-admin', 'validate'],
            'cs acc pertama' => ['customer-service', 'approve'],
            'pemilik acc pertama' => ['owner', 'approve'],
            'pemilik tolak' => ['owner', 'reject'],
            'pemilik validasi' => ['owner', 'validate'],
            'gudang tolak' => ['warehouse', 'reject'],
            'marketing validasi' => ['marketing', 'validate'],
        ];
    }

    #[DataProvider('approvalForbiddenProvider')]
    public function test_approval_permissions(string $role, string $action): void
    {
        $request = $this->cancellation($this->paidOrder());

        $this->act($role, "cancellations/{$request->public_id}/{$action}", ['reason' => 'x'], 403);
    }

    public function test_steps_cannot_be_skipped(): void
    {
        $request = $this->cancellation($this->paidOrder());

        $this->act('store-admin', "cancellations/{$request->public_id}/approve", [], 422);
        $this->act('store-admin', "cancellations/{$request->public_id}/refunded", [], 422);
    }

    public function test_rejection_keeps_order_and_allows_new_request(): void
    {
        $order = $this->paidOrder();
        $request = $this->cancellation($order);

        $this->act('customer-service', "cancellations/{$request->public_id}/reject", [], 422);
        $this->act('customer-service', "cancellations/{$request->public_id}/reject", ['reason' => 'Sudah dikemas']);

        $this->assertSame(Request::REJECTED, $request->fresh()->status);
        $this->assertSame(Order::PAID, $order->fresh()->status);
        $this->assertSame(8, $this->stock->fresh()->quantity);

        $this->act('customer-service', "cancellations/{$request->public_id}/validate", [], 422);
        $this->cancellation($order);
    }

    public function test_open_request_blocks_processing_and_shipping(): void
    {
        $order = $this->paidOrder();
        $request = $this->cancellation($order);

        $this->act('warehouse', "orders/{$order->public_ref}/process", [], 422);

        $this->act('customer-service', "cancellations/{$request->public_id}/reject", ['reason' => 'Batal ajukan']);
        $this->act('warehouse', "orders/{$order->public_ref}/process");
    }

    public function test_approval_fails_if_order_already_shipped(): void
    {
        $order = $this->paidOrder();
        $request = $this->cancellation($order);
        $this->act('customer-service', "cancellations/{$request->public_id}/validate");
        $order->forceFill(['status' => Order::SHIPPED])->save();

        $this->act('store-admin', "cancellations/{$request->public_id}/approve", [], 422);

        $this->assertSame(Request::VALIDATED, $request->fresh()->status);
        $this->assertSame(Order::SHIPPED, $order->fresh()->status);
        $this->assertSame(8, $this->stock->fresh()->quantity);
    }

    public function test_overdue_flag_only_marks_and_changes_nothing(): void
    {
        $order = $this->paidOrder();
        $request = $this->cancellation($order);

        $this->travel(8)->days();

        $this->actingAs($this->staff('customer-service'))->getJson('/api/v1/admin/cancellations')->assertJsonPath('data.items.0.is_overdue', true);

        $this->artisan('orders:expire')->assertSuccessful();
        $this->assertSame(Request::SUBMITTED, $request->fresh()->status);
        $this->assertSame(Order::PAID, $order->fresh()->status);
    }

    public function test_order_comments_follow_read_access(): void
    {
        $order = $this->paidOrder();

        $this->actingAs($this->staff('warehouse'))->postJson("/api/v1/admin/orders/{$order->public_ref}/comments", ['body' => 'Sudah dikemas'])->assertCreated();
        $this->actingAs($this->staff('owner'))->getJson("/api/v1/admin/orders/{$order->public_ref}/comments")->assertJsonCount(1, 'data.comments');
        $this->actingAs($this->staff('marketing'))->getJson("/api/v1/admin/orders/{$order->public_ref}/comments")->assertForbidden();
    }

    public function test_detail_contains_history_and_hides_secrets(): void
    {
        $order = $this->paidOrder();

        $this->actingAs($this->staff('customer-service'))->getJson("/api/v1/admin/orders/{$order->public_ref}")
            ->assertOk()
            ->assertJsonPath('data.customer_email', 'budi@example.com')
            ->assertJsonPath('data.items.0.line_total', 100000)
            ->assertJsonPath('data.histories.0.to_status', Order::PENDING_PAYMENT)
            ->assertJsonMissingPath('data.access_token_hash')
            ->assertJsonMissingPath('data.idempotency_key');
    }

    public function test_finance_breakdown_counts_courier_cost_only_after_waybill(): void
    {
        // Subtotal 100.000, voucher 10.000, ongkir 12.000 dengan gratis ongkir 2.000: dibayar 100.000 lewat QRIS.
        $order = $this->paidOrder();
        $order->forceFill(['discount_total' => 10000, 'shipping_discount' => 2000, 'total' => 100000])->save();
        PaymentEvent::create(['order_id' => $order->id, 'transaction_id' => 'trx-1', 'transaction_status' => 'settlement', 'payment_type' => 'qris', 'gross_amount' => 100000, 'payload' => []]);
        $owner = $this->staff('owner');

        $this->actingAs($owner)->getJson("/api/v1/admin/orders/{$order->public_ref}")->assertOk()
            ->assertJsonPath('data.finance.net_sales', 90000)
            ->assertJsonPath('data.finance.shipping_paid', 10000)
            ->assertJsonPath('data.finance.courier_cost', 0)
            ->assertJsonPath('data.finance.payment_fee', 777) // 0,7% × 100.000 + PPN 11%
            ->assertJsonPath('data.finance.net_income', 90000 + 10000 - 777);

        $this->actingAs($this->staff('store-admin'))->postJson("/api/v1/admin/orders/{$order->public_ref}/process")->assertOk();
        $this->postJson("/api/v1/admin/orders/{$order->public_ref}/ship", ['waybill_id' => 'JT123'])->assertOk();

        $this->actingAs($owner)->getJson("/api/v1/admin/orders/{$order->public_ref}")->assertOk()
            ->assertJsonPath('data.finance.shipped', true)
            ->assertJsonPath('data.finance.courier_cost', 12000) // tarif penuh ke kurir, subsidi ditanggung toko
            ->assertJsonPath('data.finance.net_income', 90000 + 10000 - 12000 - 777);
    }

    public function test_finance_breakdown_is_only_for_full_report_roles_and_paid_orders(): void
    {
        $paid = $this->paidOrder(1);

        foreach (['store-admin', 'customer-service'] as $role) {
            $this->actingAs($this->staff($role))->getJson("/api/v1/admin/orders/{$paid->public_ref}")->assertOk()->assertJsonPath('data.finance', null);
        }

        $this->actingAs($this->staff('owner'))->getJson("/api/v1/admin/orders/{$this->order(1)->public_ref}")->assertOk()->assertJsonPath('data.finance', null);
    }

    public function test_writes_require_enrolled_mfa(): void
    {
        $order = $this->paidOrder();
        $user = User::factory()->create(['mfa_totp_confirmed_at' => null]);
        $user->assignRole('warehouse');

        $this->actingAs($user)->postJson("/api/v1/admin/orders/{$order->public_ref}/process")->assertForbidden();
    }

    public function test_order_list_shows_products_courier_and_counts_per_tab(): void
    {
        $order = $this->paidOrder(2);
        $owner = $this->staff('owner');

        $this->actingAs($owner)->getJson('/api/v1/admin/orders?group=to_ship')->assertOk()
            ->assertJsonPath('data.items.0.id', $order->public_ref)
            ->assertJsonPath('data.items.0.products.0.quantity', 2)
            ->assertJsonPath('data.items.0.courier', 'jnt')
            ->assertJsonPath('data.items.0.service', 'ez')
            ->assertJsonPath('data.meta.counts.all', 1)
            ->assertJsonPath('data.meta.counts.to_ship', 1)
            ->assertJsonPath('data.meta.counts.completed', 0);

        $this->getJson('/api/v1/admin/orders?group=completed')->assertOk()
            ->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.meta.counts.to_ship', 1);
    }
}
