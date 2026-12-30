<?php

namespace Tests\Feature;

use App\Mail\CustomerOrderUpdate;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\Refund;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ComplaintService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\OpensRefundForm;
use Tests\TestCase;

/** D-293: form refund/retur hanya terbuka setelah CS mengizinkan, dari chat (SupportChatTest) atau lewat laporan yang dicatat CS. */
class ComplaintTest extends TestCase
{
    use OpensRefundForm, RefreshDatabase;

    private const EMAIL = 'budi@example.com';

    private User $cs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Mail::fake();
        $variant = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true])->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 100]);
        $this->cs = $this->staff('customer-service');
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function received(float $daysAgo = 1, string $status = Order::COMPLETED): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 2])->assertOk();
        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji', 'customer_email' => self::EMAIL, 'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt', 'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');
        $order = Order::where('public_ref', $ref)->firstOrFail();
        $order->forceFill(['status' => $status, 'payment_status' => 'paid', 'paid_at' => now()->subDays($daysAgo + 2)])->save();
        $order->shipment()->create(['provider' => 'manual', 'courier_code' => 'jnt', 'service_code' => 'ez', 'waybill_id' => 'RESI'.$order->id, 'status' => 'delivered', 'shipping_fee' => 10000, 'delivered_at' => now()->subDays($daysAgo)]);
        // Kabar checkout bukan bagian tes ini.
        Mail::fake();

        return $order->fresh();
    }

    private function record(Order $order, array $override = [])
    {
        return $this->actingAs($this->cs)->postJson('/api/v1/admin/complaints', [
            'order_number' => $order->order_number, 'reason_type' => 'damaged', 'message' => 'Lapor lewat WhatsApp, kue hancur.', 'reported_at' => now('Asia/Jakarta')->format('Y-m-d\TH:i'), ...$override,
        ]);
    }

    /** Laporan dari alur lama yang masih menunggu CS. */
    private function waiting(Order $order): Complaint
    {
        return Complaint::create([
            'complaint_number' => 'KM2612-000001', 'order_id' => $order->id, 'status' => Complaint::WAITING, 'reason_type' => 'damaged', 'message' => 'Kemasan penyok saat tiba.', 'reported_at' => now(), 'due_at' => now()->addDay(),
        ]);
    }

    private function submit(Order $order, array $override = [])
    {
        return $this->withHeader('Idempotency-Key', 'rf-'.str()->random(16))->postJson('/api/v1/refunds', [
            'order_number' => $order->order_number, 'contact' => self::EMAIL, 'reason_type' => 'damaged', 'customer_choice' => 'refund', 'evidence_count' => 1,
            'description' => 'Kemasan penyok dan kue hancur saat tiba.', 'contact_preference' => 'whatsapp', 'items' => [['id' => 1, 'quantity' => 1]], 'terms' => true, ...$override,
        ]);
    }

    private function act(User $user, Complaint $complaint, string $action, array $body = [])
    {
        return $this->actingAs($user)->postJson("/api/v1/admin/complaints/{$complaint->public_id}/{$action}", $body);
    }

    private function lookup(Order $order): array
    {
        return $this->postJson('/api/v1/refunds/lookup', ['order_number' => $order->order_number, 'contact' => self::EMAIL])->assertOk()->json('data');
    }

    /** @return list<string> */
    private function mails(): array
    {
        return Mail::queued(CustomerOrderUpdate::class)->map(fn (CustomerOrderUpdate $mail) => $mail->messageKey)->values()->all();
    }

    private function notified(User $user, string $event): int
    {
        return $user->notifications()->get()->filter(fn ($n) => ($n->data['event'] ?? null) === $event)->count();
    }

    public function test_the_form_is_refused_until_customer_service_allows_it(): void
    {
        $order = $this->received();
        $estimate = fn () => $this->postJson('/api/v1/refunds/estimate', ['order_number' => $order->order_number, 'contact' => self::EMAIL, 'reason_type' => 'damaged', 'items' => [['id' => 1, 'quantity' => 1]]]);
        $this->assertNull($this->lookup($order)['request']);
        $estimate()->assertJsonValidationErrors(['order' => 'permission_required']);
        $this->submit($order)->assertJsonValidationErrors(['order' => 'permission_required']);
        $this->assertSame(0, Refund::count());

        $this->openForm($order);
        $this->assertSame('opened', $this->lookup($order)['request']);
        $estimate()->assertOk();
        $response = $this->submit($order)->assertCreated()->assertJsonPath('data.order_number', $order->order_number);

        // Pesan ke CS cukup memuat nomor pesanan.
        $this->assertStringContainsString($order->order_number, $response->json('data.contact_urls.chat'));
        $this->assertStringNotContainsString(Refund::sole()->refund_number, $response->json('data.contact_urls.chat'));
        $this->assertSame(Complaint::sole()->id, Refund::sole()->complaint_id);
        $this->assertSame(1, $this->notified($this->cs, 'refund_submitted'));
        $this->assertSame(['refund_submitted'], $this->mails());
        $this->postJson('/api/v1/complaints', ['order_number' => $order->order_number])->assertStatus(405);
    }

    /** Tombol "Lihat detail retur / refund" di layar selesai: tamu mendapat akses pesanannya hanya setelah pengajuannya diterima. */
    public function test_a_guest_can_open_the_request_details_right_after_submitting(): void
    {
        $order = $this->received();
        $this->flushSession(); // sesi checkout sudah punya akses; tamu ini datang belakangan
        $url = "/api/v1/orders/{$order->public_ref}";
        $this->openForm($order);

        $this->submit($order, ['contact' => 'ani@example.com'])->assertJsonValidationErrors(['order' => 'not_found']);
        $this->getJson($url)->assertNotFound();

        $this->submit($order)->assertCreated()->assertJsonPath('data.order_ref', $order->public_ref);
        $this->getJson($url)->assertOk()->assertJsonPath('data.returns.0.refund_number', Refund::sole()->refund_number);
        $this->get("/pesanan/{$order->public_ref}/retur")->assertOk();
    }

    /** Nomor pengajuan (RF) di Ajukan Refund dan Cek Pesanan: tamu langsung ke rinciannya, asal email atau nomor HP cocok. */
    public function test_a_guest_opens_the_request_details_with_the_refund_number(): void
    {
        $order = $this->openForm($this->received());
        $this->submit($order)->assertCreated();
        $number = Refund::sole()->refund_number;
        $url = "/api/v1/orders/{$order->public_ref}";

        $this->flushSession();
        $this->postJson('/api/v1/orders/lookup', ['order_number' => $number, 'contact' => 'ani@example.com'])->assertNotFound();
        $this->getJson($url)->assertNotFound();

        foreach ([self::EMAIL, '+6281234567890'] as $contact) {
            $this->flushSession();
            $this->postJson('/api/v1/orders/lookup', ['order_number' => strtolower($number), 'contact' => $contact])->assertOk()
                ->assertJsonPath('data.public_ref', $order->public_ref)->assertJsonPath('data.section', 'retur');
            $this->getJson($url)->assertOk()->assertJsonPath('data.returns.0.refund_number', $number);
        }
    }

    public function test_the_claim_window_and_ownership_are_still_enforced(): void
    {
        $this->submit($this->openForm($this->received(8)))->assertJsonValidationErrors(['order' => 'window_closed']);
        $this->submit($this->openForm($this->received(4)), ['reason_type' => 'return_unopened'])->assertJsonValidationErrors(['order' => 'window_closed']);
        $this->submit($this->openForm($this->received(1, Order::SHIPPED)))->assertJsonValidationErrors(['order' => 'not_received']);
        $this->submit($this->received(), ['contact' => 'ani@example.com'])->assertJsonValidationErrors(['order' => 'not_found']);
        $this->assertSame(0, Refund::count());
    }

    public function test_a_recorded_report_keeps_the_claim_window_for_three_days(): void
    {
        $order = $this->received(8);
        $at = fn (float $days) => ['reported_at' => now('Asia/Jakarta')->subDays($days)->format('Y-m-d\TH:i')];

        $this->record($order, $at(-1))->assertJsonValidationErrors('reported_at');
        $this->record($order, $at(9))->assertJsonValidationErrors('reported_at');
        $this->record($order, $at(0.5))->assertJsonValidationErrors('order_number');
        $this->record($order, ['order_number' => 'TF0000-000000'])->assertJsonValidationErrors('order_number');
        $this->submit($order)->assertJsonValidationErrors(['order' => 'permission_required']);

        $this->record($order, ['order_number' => strtolower($order->order_number), ...$at(2)])->assertCreated();
        $this->record($order, $at(2))->assertJsonValidationErrors('order_number');
        $complaint = Complaint::sole();
        $this->assertSame([Complaint::OPENED, $this->cs->id], [$complaint->status, $complaint->recorded_by_user_id]);
        $this->assertSame(['complaint_opened'], $this->mails());
        $this->assertSame(1, AuditLog::where('action', 'complaint.recorded')->count());

        $this->travel(73)->hours();
        $this->submit($order)->assertJsonValidationErrors(['order' => 'permission_required']);
        $this->act($this->cs, $complaint, 'open')->assertOk();
        $this->submit($order)->assertCreated();
        $this->assertSame($complaint->id, Refund::sole()->complaint_id);
    }

    public function test_a_report_left_waiting_by_the_old_flow_still_needs_customer_service(): void
    {
        $order = $this->received(6.5);
        $complaint = $this->waiting($order);
        $this->travel(2)->days();

        $this->assertSame('waiting', $this->lookup($order)['request']);
        $this->submit($order)->assertJsonValidationErrors(['order' => 'permission_required']);
        $this->assertSame(1, app(ComplaintService::class)->remindOverdue());
        $this->act($this->cs, $complaint, 'open')->assertOk();
        $this->submit($order)->assertCreated();
    }

    public function test_closing_an_old_report_needs_a_reason_and_keeps_the_form_closed(): void
    {
        $order = $this->received();
        $complaint = $this->waiting($order);
        $this->act($this->cs, $complaint, 'close')->assertJsonValidationErrors('reason');
        $this->act($this->cs, $complaint, 'close', ['reason' => 'Pelanggan salah pesanan'])->assertOk();

        $this->assertSame('Pelanggan salah pesanan', AuditLog::where('action', 'complaint.closed')->sole()->changes['reason']);
        $this->assertStringNotContainsString('salah pesanan', json_encode($this->lookup($order)));
        $this->assertSame(['complaint_closed'], $this->mails());
        $this->act($this->cs, $complaint, 'open')->assertUnprocessable();
        $this->submit($order)->assertJsonValidationErrors(['order' => 'permission_required']);
    }

    public function test_only_customer_service_and_super_admin_can_act(): void
    {
        $order = $this->received();
        $complaint = $this->waiting($order);

        foreach (['store-admin', 'owner', 'warehouse', 'marketing'] as $role) {
            $user = $this->staff($role);
            $this->act($user, $complaint, 'open')->assertForbidden();
            $this->act($user, $complaint, 'close', ['reason' => 'Sudah selesai'])->assertForbidden();
            $this->actingAs($user)->postJson('/api/v1/admin/complaints', ['order_number' => $order->order_number])->assertForbidden();
        }

        $this->actingAs($this->staff('warehouse'))->getJson('/api/v1/admin/complaints')->assertForbidden();
        $this->actingAs($this->staff('store-admin'))->getJson('/api/v1/admin/complaints')->assertOk()->assertJsonPath('data.items.0.complaint_number', $complaint->complaint_number);
        $this->actingAs(User::factory()->create())->postJson("/api/v1/admin/complaints/{$complaint->public_id}/open")->assertForbidden();
        $this->act($this->staff('super-admin'), $complaint, 'open')->assertOk();
    }

    public function test_guests_cannot_reach_the_admin_endpoints(): void
    {
        $complaint = $this->waiting($this->received());
        $this->getJson('/api/v1/admin/complaints')->assertUnauthorized();
        $this->postJson("/api/v1/admin/complaints/{$complaint->public_id}/open")->assertUnauthorized();
    }

    public function test_requests_filed_before_this_rule_keep_working(): void
    {
        $order = $this->received(2);
        $refund = Refund::create([
            'refund_number' => 'RF2612-000001', 'public_ref' => (string) str()->ulid(), 'idempotency_key' => 'lama-1', 'order_id' => $order->id, 'status' => Refund::SUBMITTED, 'reason_type' => 'missing_item', 'customer_choice' => 'refund',
            'description' => 'Satu toples tidak ada.', 'requester_email' => self::EMAIL, 'contact_preference' => 'whatsapp', 'terms_version' => '1', 'terms_accepted_at' => now(), 'requested_amount' => 50000, 'due_at' => now()->addDays(5),
        ]);
        $refund->items()->create(['order_item_id' => $order->items->first()->id, 'quantity' => 1, 'unit_price_snapshot' => 50000, 'line_amount' => 50000]);

        $this->assertNull($refund->complaint_id);
        $this->actingAs($this->cs)->getJson("/api/v1/admin/refunds/{$refund->public_ref}")->assertOk()->assertJsonPath('data.complaint_number', null);
        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/evidence", ['result' => 'received', 'channel' => 'website', 'note' => 'Lengkap'])->assertOk();
        $this->actingAs($this->staff('store-admin'))->postJson("/api/v1/admin/refunds/{$refund->public_ref}/approve", ['approved_amount' => 50000, 'note' => 'Sesuai'])->assertOk();
        $this->assertSame(Refund::APPROVED, $refund->fresh()->status);
    }
}
