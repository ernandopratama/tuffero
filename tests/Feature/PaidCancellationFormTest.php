<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderStatusService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Form pengajuan batal untuk pesanan yang sudah dibayar (member dan Non Member). */
class PaidCancellationFormTest extends TestCase
{
    use RefreshDatabase;

    private ?string $token = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 20]);
    }

    private function order(bool $paid = true): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 1])->assertOk();

        $response = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt',
            'service' => 'ez',
        ])->assertCreated();

        $this->token = $response->json('data.token');
        $order = Order::where('public_ref', $response->json('data.public_ref'))->firstOrFail();

        return $paid ? app(OrderStatusService::class)->markPaid($order) : $order;
    }

    /** @param array<string, string> $override */
    private function body(Order $order, array $override = []): array
    {
        return ['order_number' => $order->order_number, 'contact' => $order->customer_phone, 'reason_code' => 'wrong_item', 'reason' => 'Salah pilih rasa', ...$override];
    }

    private function url(Order $order): string
    {
        return "/api/v1/orders/{$order->public_ref}/cancellation";
    }

    public function test_member_can_request_cancellation_for_paid_order(): void
    {
        // Member checkout memakai kontak akun, jadi akun harus lengkap (D-153) dan kontak form mengikuti akun.
        $user = User::factory()->create(['email' => 'budi@example.com', 'phone' => '+6281234567890', 'phone_verified_at' => now()]);
        $order = $this->actingAs($user)->order();
        $this->flushSession();

        $this->actingAs($user)->getJson("/api/v1/orders/{$order->public_ref}")->assertJsonPath('data.can_cancel', true);
        $this->actingAs($user)->postJson($this->url($order), $this->body($order, ['contact' => 'BUDI@example.com']))->assertCreated();

        $request = OrderCancellationRequest::firstOrFail();
        $this->assertSame('wrong_item', $request->reason_code);
        $this->assertSame('email', $request->channel, 'Kanal mengikuti jenis kontak yang cocok.');
        $this->assertSame(OrderCancellationRequest::SUBMITTED, $request->status);
        $this->assertSame(Order::PAID, $order->fresh()->status, 'Pengajuan tidak mengubah status pesanan.');
    }

    public function test_member_order_list_flags_open_and_rejected_requests_and_response_names_the_channel(): void
    {
        $user = User::factory()->create(['email' => 'budi@example.com', 'phone' => '+6281234567890', 'phone_verified_at' => now()]);
        $order = $this->actingAs($user)->order();

        $this->actingAs($user)->getJson('/api/v1/account/orders')->assertJsonPath('data.items.0.cancellation', null);

        $this->actingAs($user)->postJson($this->url($order), $this->body($order, ['contact' => 'budi@example.com']))
            ->assertCreated()->assertJsonPath('data.channel', 'email');
        $this->actingAs($user)->getJson('/api/v1/account/orders')->assertJsonPath('data.items.0.cancellation', 'open');

        OrderCancellationRequest::query()->update(['status' => OrderCancellationRequest::REJECTED]);
        $this->actingAs($user)->getJson('/api/v1/account/orders')->assertJsonPath('data.items.0.cancellation', 'rejected');

        OrderCancellationRequest::query()->update(['status' => OrderCancellationRequest::APPROVED]);
        $this->actingAs($user)->getJson('/api/v1/account/orders')->assertJsonPath('data.items.0.cancellation', null);
    }

    public function test_open_request_exposes_cs_contact_links_with_the_template_message(): void
    {
        $order = $this->order();
        $request = $this->postJson($this->url($order), $this->body($order))->assertCreated();
        $number = $request->json('data.request_number');

        $show = $this->getJson("/api/v1/orders/{$order->public_ref}")->assertOk();
        $wa = $show->json('data.cancellation.contact.whatsapp');
        $mail = $show->json('data.cancellation.contact.email');

        $this->assertStringStartsWith('https://wa.me/', $wa);
        $this->assertStringContainsString(rawurlencode($number), $wa);
        $this->assertStringContainsString(rawurlencode($order->order_number), $wa);
        $this->assertStringNotContainsString('Budi', urldecode($wa.$mail));
        $this->assertStringNotContainsString('budi@example.com', urldecode($wa.$mail));
        $this->assertStringStartsWith('mailto:', $mail);
        $this->assertStringContainsString('body=', $mail);

        // Setelah pengajuan selesai, tombol hubungi CS tidak ditawarkan lagi.
        OrderCancellationRequest::query()->update(['status' => OrderCancellationRequest::REJECTED]);
        $this->getJson("/api/v1/orders/{$order->public_ref}")->assertJsonPath('data.cancellation.contact', null);
    }

    public function test_guest_with_token_or_session_can_request(): void
    {
        $order = $this->order();
        $this->flushSession();

        $this->withHeader('X-Order-Token', $this->token)->postJson($this->url($order), $this->body($order))->assertCreated();

        $second = $this->order();
        $this->flushSession();
        $this->withSession(["order_access.{$second->public_ref}" => true])->postJson($this->url($second), $this->body($second))->assertCreated();

        $this->assertSame(2, OrderCancellationRequest::count());
    }

    public function test_guest_without_access_gets_not_found(): void
    {
        $order = $this->order();
        $this->flushSession();

        $this->postJson($this->url($order), $this->body($order))->assertNotFound();
        $this->withHeader('X-Order-Token', 'salah')->postJson($this->url($order), $this->body($order))->assertNotFound();
        $this->postJson('/api/v1/orders/'.str()->uuid().'/cancellation', $this->body($order))->assertNotFound();
        $this->assertSame(0, OrderCancellationRequest::count());
    }

    public function test_mismatched_contact_or_order_number_is_rejected_with_the_same_answer(): void
    {
        $order = $this->order();
        $other = $this->order();

        foreach ([['contact' => '089999999999'], ['contact' => 'lain@example.com'], ['order_number' => 'TF-TIDAK-ADA'], ['order_number' => $other->order_number]] as $override) {
            $this->postJson($this->url($order), $this->body($order, $override))
                ->assertUnprocessable()
                ->assertExactJson(['success' => false, 'message' => 'Order details do not match.', 'errors' => ['order' => ['contact_mismatch']]]);
        }

        $this->assertSame(0, OrderCancellationRequest::count());
    }

    public function test_unpaid_order_cannot_use_the_request_form(): void
    {
        $order = $this->order(paid: false);

        $this->getJson("/api/v1/orders/{$order->public_ref}")->assertJsonPath('data.can_cancel', false);
        $this->postJson($this->url($order), $this->body($order))->assertUnprocessable()->assertJsonPath('errors.order.0', 'not_cancellable');
        $this->assertSame(0, OrderCancellationRequest::count());
    }

    public function test_shipped_order_cannot_use_the_request_form(): void
    {
        $order = $this->order();
        $order->forceFill(['status' => Order::SHIPPED])->save();

        $this->postJson($this->url($order), $this->body($order))->assertUnprocessable()->assertJsonPath('errors.order.0', 'not_cancellable');
    }

    public function test_reason_text_and_choice_are_required(): void
    {
        $order = $this->order();

        $this->postJson($this->url($order), $this->body($order, ['reason' => '']))->assertJsonValidationErrors(['reason' => 'reason_required']);
        $this->postJson($this->url($order), $this->body($order, ['reason_code' => 'other', 'reason' => '']))->assertJsonValidationErrors(['reason' => 'reason_required']);
        $this->postJson($this->url($order), $this->body($order, ['reason_code' => '']))->assertJsonValidationErrors(['reason_code' => 'reason_code_required']);
        $this->postJson($this->url($order), $this->body($order, ['reason_code' => 'refund_now']))->assertJsonValidationErrors(['reason_code' => 'reason_code_required']);
        $this->postJson($this->url($order), $this->body($order, ['reason' => str_repeat('a', 501)]))->assertJsonValidationErrors(['reason' => 'reason_too_long']);

        $this->assertSame(0, OrderCancellationRequest::count());
    }

    public function test_duplicate_request_is_rejected(): void
    {
        $order = $this->order();

        $this->postJson($this->url($order), $this->body($order))->assertCreated();
        $this->postJson($this->url($order), $this->body($order, ['reason_code' => 'other', 'reason' => 'Lagi']))->assertUnprocessable()->assertJsonPath('errors.order.0', 'already_requested');
        $this->getJson("/api/v1/orders/{$order->public_ref}")->assertJsonPath('data.can_cancel', false);
        $this->assertSame(1, OrderCancellationRequest::count());
    }

    public function test_requests_are_throttled(): void
    {
        $order = $this->order();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson($this->url($order), $this->body($order, ['contact' => '089999999999']))->assertUnprocessable();
        }

        $this->postJson($this->url($order), $this->body($order))->assertTooManyRequests();
        $this->assertSame(0, OrderCancellationRequest::count());
    }

    public function test_request_reaches_the_admin_cancellation_queue_with_its_reason_label(): void
    {
        $order = $this->order();
        $this->postJson($this->url($order), $this->body($order))->assertCreated();

        $admin = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $admin->assignRole('store-admin');

        $this->actingAs($admin)->getJson('/api/v1/admin/cancellations')
            ->assertOk()
            ->assertJsonPath('data.items.0.order_number', $order->order_number)
            ->assertJsonPath('data.items.0.reason_label', 'Salah pilih produk atau jumlah');
    }
}
