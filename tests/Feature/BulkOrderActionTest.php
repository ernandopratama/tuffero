<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderHoldService;
use App\Services\OrderStatusService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** D-228: Terima (Dibayar ke Diproses) dan Proses (resi Biteship) massal dari halaman Pesanan dan Pengemasan. */
class BulkOrderActionTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Cache::flush();
        config(['services.biteship.key' => 'test-key', 'services.biteship.origin_postal_code' => '65151']);

        Warehouse::where('code', 'MLG')->update(['address' => 'Jl. Gudang 1, Malang', 'postal_code' => '65151', 'phone' => '081252507880']);
        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 50]);

        $this->staff = $this->user('warehouse');
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function order(bool $paid = true): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 1])->assertOk();

        $ref = $this->withHeader('Idempotency-Key', 'key-'.Str::random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji', 'customer_email' => 'budi@example.com', 'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt', 'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        $order = Order::where('public_ref', $ref)->firstOrFail();

        if ($paid) {
            app(OrderStatusService::class)->markPaid($order);
        }

        return $order->fresh();
    }

    private function bulk(string $action, array $ids, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->staff)->postJson("/api/v1/admin/orders/bulk/{$action}", ['ids' => $ids]);
    }

    private function results($response): array
    {
        return collect($response->assertOk()->json('data.results'))->keyBy('id')->all();
    }

    public function test_process_moves_only_eligible_orders_and_skips_others_with_reason(): void
    {
        $paid = $this->order();
        $unpaid = $this->order(false);
        $held = $this->order();
        app(OrderHoldService::class)->hold($held, 'Cek alamat dengan pelanggan', $this->user('store-admin'));
        $stock = InventoryStock::value('quantity');

        $results = $this->results($this->bulk('process', [$paid->public_ref, $unpaid->public_ref, $held->public_ref, (string) Str::uuid()]));

        $this->assertSame('done', $results[$paid->public_ref]['result']);
        $this->assertSame('skipped', $results[$unpaid->public_ref]['result']);
        $this->assertSame('Hanya pesanan yang sudah dibayar yang bisa diproses.', $results[$unpaid->public_ref]['reason']);
        $this->assertSame('Pesanan sedang ditahan staf. Lepas hold dulu.', $results[$held->public_ref]['reason']);
        $this->assertCount(4, $results);

        $this->assertSame(Order::PROCESSING, $paid->fresh()->status);
        $this->assertSame(Order::PENDING_PAYMENT, $unpaid->fresh()->status);
        $this->assertSame(Order::PAID, $held->fresh()->status);
        $this->assertSame('paid', $paid->fresh()->payment_status);
        $this->assertSame($stock, InventoryStock::value('quantity')); // stok sudah dipotong saat dibayar; terima tidak mengubahnya lagi
        $this->assertDatabaseHas('order_status_histories', ['order_id' => $paid->id, 'to_status' => Order::PROCESSING, 'actor_user_id' => $this->staff->id]);

        // Tiga pesanan yang ada tercatat di audit log dengan satu batch dan hasilnya; id tak dikenal tidak punya pesanan untuk dicatat.
        $logs = AuditLog::where('action', 'order.bulk_processed')->get();
        $this->assertCount(3, $logs);
        $this->assertCount(1, $logs->pluck('changes.batch')->unique());
        $this->assertSame($this->staff->id, $logs->first()->actor_user_id);
    }

    public function test_repeated_request_is_safe(): void
    {
        $order = $this->order();

        $this->bulk('process', [$order->public_ref])->assertOk();
        $again = $this->results($this->bulk('process', [$order->public_ref]));

        $this->assertSame('skipped', $again[$order->public_ref]['result']);
        $this->assertSame(1, $order->histories()->where('to_status', Order::PROCESSING)->count());
    }

    public function test_arrange_creates_biteship_order_per_order_and_one_failure_does_not_stop_others(): void
    {
        Http::fakeSequence('api.biteship.com/v1/orders')
            ->push(['success' => true, 'id' => 'bt-1', 'status' => 'confirmed', 'courier' => ['tracking_id' => 't-1', 'waybill_id' => 'WYB-1']])
            ->push(['success' => false, 'error' => 'Saldo tidak cukup', 'code' => 40002002], 400)
            ->push(['success' => true, 'id' => 'bt-3', 'status' => 'confirmed', 'courier' => ['tracking_id' => 't-3', 'waybill_id' => 'WYB-3']]);
        [$first, $second, $third] = [$this->order(), $this->order(), $this->order()];

        // Browser mengirim per 2 pesanan dengan satu batch (BULK_ARRANGE_LIMIT).
        $batch = (string) Str::uuid();
        $results = [
            ...$this->results($this->actingAs($this->staff)->postJson('/api/v1/admin/orders/bulk/arrange', ['ids' => [$first->public_ref, $second->public_ref], 'batch' => $batch])),
            ...$this->results($this->actingAs($this->staff)->postJson('/api/v1/admin/orders/bulk/arrange', ['ids' => [$third->public_ref], 'batch' => $batch])),
        ];

        $this->assertSame('done', $results[$first->public_ref]['result']);
        $this->assertSame('skipped', $results[$second->public_ref]['result']);
        $this->assertNotEmpty($results[$second->public_ref]['reason']);
        $this->assertSame('done', $results[$third->public_ref]['result']);
        $this->assertSame(Order::PROCESSING, $first->fresh()->status);
        $this->assertSame(Order::PAID, $second->fresh()->status);
        $this->assertDatabaseMissing('shipments', ['order_id' => $second->id]);
        $this->assertDatabaseHas('shipments', ['order_id' => $third->id, 'provider' => 'biteship', 'waybill_id' => 'WYB-3']);
        // Pesan resi ke pelanggan sama dengan aksi satuan (D-157).
        $this->assertDatabaseHas('customer_notifications', ['order_id' => $first->id]);
        $this->assertSame([$batch], AuditLog::where('action', 'order.bulk_arranged')->pluck('changes')->pluck('batch')->unique()->values()->all());
        $this->assertSame(3, AuditLog::where('action', 'order.bulk_arranged')->count());

        // Dikirim ulang: pesanan yang sudah punya resi dilewati tanpa order Biteship baru.
        $again = $this->results($this->bulk('arrange', [$first->public_ref]));
        $this->assertSame('Pesanan ini sudah punya resi.', $again[$first->public_ref]['reason']);
        Http::assertSentCount(3);
    }

    public function test_limits_and_permissions(): void
    {
        $order = $this->order();
        $ids = fn (int $count) => collect(range(1, $count))->map(fn () => (string) Str::uuid())->all();

        $this->bulk('arrange', $ids(3))->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->bulk('process', $ids(51))->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->bulk('process', [])->assertStatus(422);
        $this->bulk('process', ['bukan-uuid'])->assertStatus(422);

        // Customer Service tidak punya orders.update_status maupun shipments.manage.
        $cs = $this->user('customer-service');
        $this->bulk('process', [$order->public_ref], $cs)->assertForbidden();
        $this->bulk('arrange', [$order->public_ref], $cs)->assertForbidden();

        $this->assertSame(Order::PAID, $order->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'like', 'order.bulk_%')->count());
    }
}
