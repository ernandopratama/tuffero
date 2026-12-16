<?php

namespace Tests\Feature;

use App\Models\AuditLog;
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
 * HPP per varian (D-230): hanya staf yang berhak melihat dan mengubahnya, tidak pernah ke toko, dan disalin ke item pesanan saat checkout.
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

    public function test_store_admin_sets_cost_and_change_is_audited(): void
    {
        $this->saveVariant($this->staff('store-admin'), ['cost_price' => 30000])->assertOk()->assertJsonPath('data.variants.0.cost_price', 30000);

        $this->assertSame(30000, $this->variant->fresh()->cost_price);
        $this->assertTrue(AuditLog::where('action', 'variant.updated')->exists());

        // Tidak dikirim = tidak diubah; kosong = dikosongkan.
        $this->saveVariant($this->staff('store-admin'), [])->assertOk();
        $this->assertSame(30000, $this->variant->fresh()->cost_price);
        $this->saveVariant($this->staff('store-admin'), ['cost_price' => null])->assertOk();
        $this->assertNull($this->variant->fresh()->cost_price);

        $this->saveVariant($this->staff('store-admin'), ['cost_price' => -1])->assertUnprocessable()->assertJsonValidationErrors('cost_price');
    }

    public function test_cost_is_only_visible_to_permitted_staff_and_never_to_the_store(): void
    {
        $this->variant->forceFill(['cost_price' => 30000])->save();
        $url = "/api/v1/admin/products/{$this->variant->product->public_id}";

        foreach (['store-admin', 'owner'] as $role) {
            $this->actingAs($this->staff($role))->getJson($url)->assertOk()->assertJsonPath('data.variants.0.cost_price', 30000);
        }

        foreach (['warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->getJson($url)->assertOk()->assertJsonMissingPath('data.variants.0.cost_price');
        }

        $this->assertStringNotContainsString('cost_price', $this->getJson('/api/v1/catalog')->assertOk()->getContent());
        $this->assertStringNotContainsString('30000', (string) json_encode($this->variant->fresh()->toArray()));
    }

    public function test_order_keeps_cost_from_checkout_and_shows_net_profit(): void
    {
        $this->variant->forceFill(['cost_price' => 30000])->save();
        $order = $this->paidOrder();
        $this->variant->forceFill(['cost_price' => 45000])->save(); // HPP naik setelah pesanan dibuat

        $this->assertSame(30000, $order->items()->value('unit_cost_snapshot'));

        // Subtotal 100.000, ongkir 12.000 dibayar pelanggan, belum ada resi; QRIS 0,7% × 112.000 + PPN = 870.
        $this->actingAs($this->staff('owner'))->getJson("/api/v1/admin/orders/{$order->public_ref}")->assertOk()
            ->assertJsonPath('data.finance.cost', 60000)
            ->assertJsonPath('data.finance.cost_missing', 0)
            ->assertJsonPath('data.finance.gross_profit', 100000 + 12000 - 870)
            ->assertJsonPath('data.finance.profit', 100000 + 12000 - 870 - 60000);
    }

    public function test_order_without_cost_does_not_guess_net_profit(): void
    {
        $order = $this->paidOrder();

        $this->actingAs($this->staff('owner'))->getJson("/api/v1/admin/orders/{$order->public_ref}")->assertOk()
            ->assertJsonPath('data.finance.cost_missing', 1)
            ->assertJsonPath('data.finance.profit', null);
    }
}
