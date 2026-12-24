<?php

namespace Tests\Feature;

use App\Mail\CustomerOrderUpdate;
use App\Models\AuditLog;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderStatusService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Hold pesanan: otomatis dari pengajuan batal terbuka, manual oleh staf; lepas hold. */
class OrderHoldTest extends TestCase
{
    use RefreshDatabase;

    private InventoryStock $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        $this->stock = InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 20]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function paidOrder(): Order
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

        $order = app(OrderStatusService::class)->markPaid(Order::where('public_ref', $ref)->firstOrFail());
        // Pesanan member: email pelanggan hanya dikirim ke member, tamu lewat WhatsApp saja (D-160).
        $order->update(['user_id' => User::factory()->create()->id]);

        return $order;
    }

    /** Pesanan dibayar dengan pengajuan batal terbuka (hold otomatis). */
    private function autoHeld(): Order
    {
        $order = $this->paidOrder();
        $this->withSession(["order_access.{$order->public_ref}" => true])->postJson("/api/v1/orders/{$order->public_ref}/cancellation", [
            'order_number' => $order->order_number, 'contact' => $order->customer_email, 'reason_code' => 'changed_mind', 'reason' => 'Tidak jadi',
        ])->assertCreated();

        return $order;
    }

    private function release(User $user, Order $order, string $reason = 'Pelanggan sudah dihubungi, lanjut kirim')
    {
        return $this->actingAs($user)->postJson("/api/v1/admin/orders/{$order->public_ref}/release-hold", ['reason' => $reason]);
    }

    private function hold(User $user, Order $order, string $reason = 'Alamat perlu dicek')
    {
        return $this->actingAs($user)->postJson("/api/v1/admin/orders/{$order->public_ref}/hold", ['reason' => $reason]);
    }

    /** @return array{status: string, payment_status: string, reserved: int, quantity: int} */
    private function snapshot(Order $order): array
    {
        $order->refresh();
        $this->stock->refresh();

        return ['status' => $order->status, 'payment_status' => $order->payment_status, 'reserved' => (int) $this->stock->reserved, 'quantity' => (int) $this->stock->quantity];
    }

    public function test_open_cancellation_shows_hold_in_list_detail_and_fulfillment(): void
    {
        $order = $this->autoHeld();
        $plain = $this->paidOrder();
        $admin = $this->staff('store-admin');

        $rows = collect($this->actingAs($admin)->getJson('/api/v1/admin/orders')->assertOk()->json('data.items'))->keyBy('order_number');
        $this->assertSame(['auto' => true, 'manual' => false], $rows[$order->order_number]['hold']);
        $this->assertNull($rows[$plain->order_number]['hold'], 'Pesanan tanpa hold tidak bertanda.');

        $this->actingAs($admin)->getJson("/api/v1/admin/orders/{$order->public_ref}")->assertJsonPath('data.hold.auto', true);

        $queue = collect($this->actingAs($this->staff('warehouse'))->getJson('/api/v1/admin/fulfillment')->assertOk()->json('data.items'))->keyBy('order_number');
        $this->assertTrue($queue[$order->order_number]['hold']['auto']);
        $this->assertNull($queue[$plain->order_number]['hold']);
    }

    public function test_hold_notifies_store_admin_and_warehouse(): void
    {
        $admin = $this->staff('store-admin');
        $warehouse = $this->staff('warehouse');
        $this->autoHeld();

        $this->assertSame(1, $admin->notifications()->where('data->event', 'order_hold')->count());
        $this->assertSame(1, $warehouse->notifications()->where('data->event', 'order_hold')->count());
    }

    public function test_super_admin_releases_auto_hold_closing_the_request_and_queueing_email(): void
    {
        Mail::fake();
        $order = $this->autoHeld();
        $before = $this->snapshot($order);
        $super = $this->staff('super-admin');
        $warehouse = $this->staff('warehouse');

        $this->release($super, $order)->assertOk();

        $request = OrderCancellationRequest::firstOrFail();
        $this->assertSame(OrderCancellationRequest::REJECTED, $request->status);
        $this->assertSame('Pelanggan sudah dihubungi, lanjut kirim', $request->rejection_reason);
        $this->assertSame($super->id, $request->rejected_by_user_id);
        $this->assertSame($before, $this->snapshot($order), 'Lepas hold tidak mengubah status pesanan, pembayaran, atau stok.');

        Mail::assertQueued(CustomerOrderUpdate::class, fn (CustomerOrderUpdate $mail) => $mail->messageKey === 'cancellation_rejected');
        $log = AuditLog::where('action', 'order.hold_released')->firstOrFail();
        $this->assertSame($super->id, $log->actor_user_id);
        $this->assertSame([$request->request_number], $log->changes['closed_requests']);
        $this->assertSame(1, $warehouse->notifications()->where('data->event', 'order_hold_released')->count());

        // Hold sudah lepas: pesanan bisa diproses lagi.
        app(OrderStatusService::class)->startProcessing($order->fresh(), $this->staff('warehouse'));
        $this->assertSame(Order::PROCESSING, $order->fresh()->status);
    }

    public function test_store_admin_cannot_release_auto_hold(): void
    {
        $order = $this->autoHeld();

        $this->release($this->staff('store-admin'), $order)->assertForbidden();
        $this->assertTrue(OrderCancellationRequest::firstOrFail()->isOpen());
        $this->assertSame(0, AuditLog::where('action', 'order.hold_released')->count());
    }

    public function test_owner_can_neither_hold_nor_release(): void
    {
        $owner = $this->staff('owner');
        $auto = $this->autoHeld();
        $plain = $this->paidOrder();
        $this->hold($this->staff('store-admin'), $plain)->assertOk();

        $this->release($owner, $auto)->assertForbidden();
        $this->release($owner, $plain)->assertForbidden();
        $this->hold($owner, $this->paidOrder())->assertForbidden();
        $this->assertNotNull($plain->fresh()->held_at);
        $this->actingAs($owner)->getJson("/api/v1/admin/orders/{$plain->public_ref}")->assertOk()->assertJsonPath('data.hold.manual', true);
    }

    public function test_reason_is_required(): void
    {
        $order = $this->autoHeld();
        $super = $this->staff('super-admin');

        $this->release($super, $order, '')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->release($super, $order, '   ')->assertUnprocessable();
        $this->hold($super, $this->paidOrder(), '')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertTrue(OrderCancellationRequest::firstOrFail()->isOpen());
    }

    public function test_store_admin_and_super_admin_can_hold_and_release_manually(): void
    {
        foreach (['store-admin', 'super-admin'] as $role) {
            $user = $this->staff($role);
            $order = $this->paidOrder();
            $before = $this->snapshot($order);

            $this->hold($user, $order)->assertOk();
            $this->assertNotNull($order->fresh()->held_at, $role);
            $this->assertSame($user->id, $order->fresh()->held_by_user_id);

            // Hold manual menahan langkah gudang seperti hold otomatis.
            $this->actingAs($this->staff('warehouse'))->postJson("/api/v1/admin/orders/{$order->public_ref}/process")->assertUnprocessable();

            $this->release($user, $order)->assertOk();
            $this->assertNull($order->fresh()->held_at);
            $this->assertSame($before, $this->snapshot($order), $role);
        }

        $this->assertSame(2, AuditLog::where('action', 'order.hold_placed')->count());
        $this->assertSame(2, AuditLog::where('action', 'order.hold_released')->count());
    }

    public function test_manual_hold_only_for_paid_orders_not_shipped(): void
    {
        $admin = $this->staff('store-admin');
        $order = $this->paidOrder();
        $order->forceFill(['status' => Order::SHIPPED])->save();

        $this->hold($admin, $order)->assertUnprocessable()->assertJsonValidationErrors('hold');
        $this->assertNull($order->fresh()->held_at);
    }

    public function test_releasing_twice_is_safe(): void
    {
        Mail::fake();
        $order = $this->autoHeld();
        $super = $this->staff('super-admin');

        $this->release($super, $order)->assertOk();
        $this->release($super, $order, 'Lagi')->assertUnprocessable()->assertJsonValidationErrors('hold');

        $this->assertSame('Pelanggan sudah dihubungi, lanjut kirim', OrderCancellationRequest::firstOrFail()->rejection_reason);
        $this->assertSame(1, AuditLog::where('action', 'order.hold_released')->count());
        Mail::assertQueuedCount(3); // pembayaran diterima + pengajuan diterima + pengajuan ditutup, pelepasan kedua tidak mengirim lagi
    }

    public function test_order_without_hold_is_untouched(): void
    {
        $order = $this->paidOrder();
        $before = $this->snapshot($order);

        $this->release($this->staff('super-admin'), $order)->assertUnprocessable();
        $this->assertSame($before, $this->snapshot($order));
        $this->assertSame(0, AuditLog::where('action', 'order.hold_released')->count());
    }
}
