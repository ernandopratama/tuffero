<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderStatusService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * HPP tidak dipakai lagi (D-240): isi lama di database tidak tampil, tidak berubah, dan tidak disalin ke pesanan.
 */
class ProductCostTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DatabaseSeeder::class);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $this->variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $this->variant->id, 'quantity' => 20]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** @param array<string, mixed> $changes */
    private function saveVariant(User $user, array $changes): TestResponse
    {
        return $this->actingAs($user)->patchJson("/api/v1/admin/variants/{$this->variant->public_id}", [
            'sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500, ...$changes,
        ]);
    }

    private function paidOrder(): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 2])->assertOk();
        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji', 'customer_email' => 'budi@example.com', 'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt', 'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        $order = app(OrderStatusService::class)->markPaid(Order::where('public_ref', $ref)->firstOrFail());
        PaymentEvent::create(['order_id' => $order->id, 'transaction_id' => 'trx-'.$order->id, 'transaction_status' => 'settlement', 'payment_type' => 'qris', 'gross_amount' => $order->total, 'payload' => []]);

        return $order;
    }

    public function test_stored_cost_is_never_exposed_changed_or_copied(): void
    {
        $this->variant->forceFill(['cost_price' => 30000])->save();
        $order = $this->paidOrder();
        $this->assertNull($order->items()->value('unit_cost_snapshot'));

        $this->actingAs($this->staff('owner'))->getJson("/api/v1/admin/orders/{$order->public_ref}")->assertOk()
            ->assertJsonPath('data.finance.net_income', 100000 + 12000 - 870) // QRIS 0,7% × 112.000 + PPN = 870
            ->assertJsonMissingPath('data.finance.cost');

        $this->saveVariant($this->staff('store-admin'), ['cost_price' => 1])->assertOk()->assertJsonMissingPath('data.variants.0.cost_price');
        $this->assertSame(30000, $this->variant->fresh()->cost_price);
        $this->assertArrayNotHasKey('cost_price', $this->variant->fresh()->toArray());
        $this->assertStringNotContainsString('cost_price', $this->getJson('/api/v1/catalog')->assertOk()->getContent());
    }
}
