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
use Tests\TestCase;

/** D-282: pelanggan melapor ke CS dulu, form refund/retur hanya menerima pesanan yang laporannya dibuka CS. */
class ComplaintTest extends TestCase
{
    use RefreshDatabase;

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

    private function report(Order $order, array $override = [])
    {
        return $this->postJson('/api/v1/complaints', [
            'order_number' => $order->order_number, 'contact' => self::EMAIL, 'reason_type' => 'damaged', 'message' => 'Kemasan penyok dan kue hancur.', ...$override,
        ]);
    }

    private function reported(Order $order, array $override = []): Complaint
    {
        $this->report($order, $override)->assertCreated();

        return Complaint::latest('id')->firstOrFail();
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

    public function test_a_request_without_an_opened_report_is_refused_by_the_server(): void
    {
        $order = $this->received();
        $base = ['order_number' => $order->order_number, 'contact' => self::EMAIL, 'reason_type' => 'damaged', 'items' => [['id' => 1, 'quantity' => 1]]];

        foreach (['damaged', 'wrong_item', 'missing_item', 'not_fit_for_consumption', 'return_unopened', 'other'] as $reason) {
            $this->submit($order, ['reason_type' => $reason, 'packing' => true])->assertUnprocessable()->assertJsonValidationErrors(['order' => 'complaint_required']);
            $this->travel(1)->minutes();
        }

        $this->postJson('/api/v1/refunds/estimate', $base)->assertJsonValidationErrors(['order' => 'complaint_required']);

        // Laporan yang belum dibuka juga belum cukup.
        $this->reported($order);
        $this->submit($order)->assertJsonValidationErrors(['order' => 'complaint_required']);
        $this->assertSame(0, Refund::count());
    }

    public function test_after_customer_service_opens_the_report_the_customer_can_submit(): void
    {
        $order = $this->received();
        $complaint = $this->reported($order);
        $this->assertMatchesRegularExpression('/^KM\d{4}-\d{6}$/', $complaint->complaint_number);
        $this->assertSame('waiting', $this->lookup($order)['complaint']['status']);
        $this->assertSame(1, $this->notified($this->cs, 'complaint_submitted'));

        $this->act($this->cs, $complaint, 'open')->assertOk();
        $this->assertSame('opened', $this->lookup($order)['complaint']['status']);
        $audit = AuditLog::where('action', 'complaint.opened')->sole();
        $this->assertSame($this->cs->id, $audit->actor_user_id);

        $this->submit($order)->assertCreated();
        $this->assertSame($complaint->id, Refund::sole()->complaint_id);
        $this->assertSame(['complaint_submitted', 'complaint_opened', 'refund_submitted'], $this->mails());
        $this->act($this->cs, $complaint, 'open')->assertUnprocessable();
    }

    public function test_only_customer_service_and_super_admin_can_act(): void
    {
        $order = $this->received();
        $complaint = $this->reported($order);
        $record = ['order_number' => $order->order_number, 'reason_type' => 'damaged', 'message' => 'Kue hancur saat tiba.', 'reported_at' => now('Asia/Jakarta')->format('Y-m-d\TH:i')];

        foreach (['store-admin', 'owner', 'warehouse', 'marketing'] as $role) {
            $user = $this->staff($role);
            $this->act($user, $complaint, 'open')->assertForbidden();
            $this->act($user, $complaint, 'close', ['reason' => 'Sudah selesai'])->assertForbidden();
            $this->actingAs($user)->postJson('/api/v1/admin/complaints', $record)->assertForbidden();
        }

        $this->actingAs($this->staff('warehouse'))->getJson('/api/v1/admin/complaints')->assertForbidden();
        $this->actingAs($this->staff('store-admin'))->getJson('/api/v1/admin/complaints')->assertOk()->assertJsonPath('data.items.0.complaint_number', $complaint->complaint_number);
        $this->actingAs(User::factory()->create())->postJson("/api/v1/admin/complaints/{$complaint->public_id}/open")->assertForbidden();
        $this->assertSame(Complaint::WAITING, $complaint->fresh()->status);
        $this->act($this->staff('super-admin'), $complaint, 'open')->assertOk();
    }

    public function test_guests_cannot_reach_the_admin_endpoints(): void
    {
        $complaint = $this->reported($this->received());
        $this->getJson('/api/v1/admin/complaints')->assertUnauthorized();
        $this->postJson("/api/v1/admin/complaints/{$complaint->public_id}/open")->assertUnauthorized();
    }

    public function test_someone_else_cannot_report_or_use_another_order(): void
    {
        $mine = $this->received();
        $theirs = $this->received();
        $theirs->forceFill(['customer_email' => 'ani@example.com', 'customer_phone' => '6281200000000'])->save();

        $this->report($theirs)->assertUnprocessable()->assertJsonValidationErrors(['order' => 'not_found']);
        $this->report($mine, ['order_number' => 'TF0000-000000'])->assertJsonValidationErrors(['order' => 'not_found']);

        // Laporan yang dibuka hanya berlaku untuk pesanannya sendiri.
        $this->act($this->cs, $this->reported($mine), 'open')->assertOk();
        $this->submit($theirs, ['contact' => 'ani@example.com'])->assertJsonValidationErrors(['order' => 'complaint_required']);
        $this->submit($theirs)->assertJsonValidationErrors(['order' => 'not_found']);
    }

    public function test_a_second_report_returns_the_running_one(): void
    {
        $order = $this->received();
        $complaint = $this->reported($order);

        $this->report($order, ['message' => 'Laporan kedua karena klik ganda.'])->assertOk()->assertJsonPath('data.number', $complaint->complaint_number);
        $this->assertSame(1, Complaint::count());
        $this->assertSame(['complaint_submitted'], $this->mails());
    }

    public function test_the_claim_window_counts_until_the_customer_reports(): void
    {
        $order = $this->received(6.5);
        $complaint = $this->reported($order);

        // CS baru membuka setelah hari ke-7: hak klaim tetap ada, tetapi batas 3 hari retur utuh memang sudah lewat saat melapor.
        $this->travel(2)->days();
        $this->act($this->cs, $complaint, 'open')->assertOk();
        $this->assertTrue($this->lookup($order)['windows']['claim']['open']);
        $this->submit($order, ['reason_type' => 'return_unopened'])->assertJsonValidationErrors(['order' => 'window_closed']);
        $this->submit($order)->assertCreated();

        $this->report($this->received(8))->assertJsonValidationErrors(['order' => 'window_closed']);
        $this->report($this->received(1, Order::SHIPPED))->assertJsonValidationErrors(['order' => 'not_received']);
    }

    public function test_the_opened_form_expires_after_three_days_and_can_be_opened_again(): void
    {
        $order = $this->received();
        $complaint = $this->reported($order);
        $this->act($this->cs, $complaint, 'open')->assertOk();

        $this->travel(73)->hours();
        $this->submit($order)->assertJsonValidationErrors(['order' => 'complaint_required']);
        $this->assertSame('expired', $this->lookup($order)['complaint']['status']);

        $this->act($this->cs, $complaint, 'open')->assertOk();
        $this->submit($order)->assertCreated();
        $this->assertSame(2, AuditLog::where('action', 'complaint.opened')->count());
        $this->assertSame(2, collect($this->mails())->filter(fn ($key) => $key === 'complaint_opened')->count());
    }

    public function test_closing_needs_a_reason_and_the_customer_may_report_again(): void
    {
        $order = $this->received();
        $complaint = $this->reported($order);
        $this->act($this->cs, $complaint, 'close')->assertJsonValidationErrors('reason');
        $this->act($this->cs, $complaint, 'close', ['reason' => 'Pelanggan salah pesanan'])->assertOk();

        $this->assertSame('Pelanggan salah pesanan', AuditLog::where('action', 'complaint.closed')->sole()->changes['reason']);
        $this->assertStringNotContainsString('salah pesanan', json_encode($this->lookup($order)));
        $this->assertSame(['complaint_submitted', 'complaint_closed'], $this->mails());
        $this->act($this->cs, $complaint, 'open')->assertUnprocessable();
        $this->submit($order)->assertJsonValidationErrors(['order' => 'complaint_required']);
        $this->reported($order);
    }

    public function test_staff_record_a_report_that_came_in_by_chat(): void
    {
        $order = $this->received(8);
        $at = fn (float $days) => now('Asia/Jakarta')->subDays($days)->format('Y-m-d\TH:i');
        $record = fn (array $override = []) => $this->actingAs($this->cs)->postJson('/api/v1/admin/complaints', [
            'order_number' => strtolower($order->order_number), 'reason_type' => 'damaged', 'message' => 'Lapor lewat WhatsApp, kue hancur.', 'reported_at' => $at(2), ...$override,
        ]);

        $record(['reported_at' => $at(-1)])->assertJsonValidationErrors('reported_at');
        $record(['reported_at' => $at(9)])->assertJsonValidationErrors('reported_at');
        $record(['reported_at' => $at(0.5)])->assertJsonValidationErrors('order_number');
        $record(['order_number' => 'TF0000-000000'])->assertJsonValidationErrors('order_number');
        $record()->assertCreated();
        $record()->assertJsonValidationErrors('order_number');

        $this->assertSame($this->cs->id, Complaint::sole()->recorded_by_user_id);
        $this->assertSame(1, AuditLog::where('action', 'complaint.recorded')->count());
        $this->act($this->cs, Complaint::sole(), 'open')->assertOk();
        $this->submit($order)->assertCreated();
    }

    public function test_a_late_answer_is_reported_once_and_opens_nothing(): void
    {
        $admin = $this->staff('store-admin');
        $super = $this->staff('super-admin');
        $complaint = $this->reported($this->received());
        $service = app(ComplaintService::class);

        $this->assertSame(0, $service->remindOverdue());
        $this->travelTo($complaint->due_at->addMinute());
        $this->assertSame([1, 0], [$service->remindOverdue(), $service->remindOverdue()]);
        $this->assertSame([1, 1], [$this->notified($admin, 'complaint_overdue'), $this->notified($super, 'complaint_overdue')]);
        $this->assertSame(Complaint::WAITING, $complaint->fresh()->status);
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
