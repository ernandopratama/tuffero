<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\RefundService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\OpensRefundForm;
use Tests\TestCase;

/**
 * Refund per barang lewat Refund API Midtrans (D-246): bawaan mati, hanya setelah ACC Admin Toko dengan pilihan dana kembali,
 * hanya kartu, QRIS, GoPay, ShopeePay; virtual account dan kegagalan tetap transfer manual. Jumlah dari database.
 */
class ItemAutoRefundTest extends TestCase
{
    use OpensRefundForm, RefreshDatabase;

    private const REFUND_URL = 'api.sandbox.midtrans.com/v2/*/refund';

    private const STATUS_URL = 'api.sandbox.midtrans.com/v2/*/status';

    private User $cs;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        config(['services.midtrans.server_key' => 'SB-server', 'services.midtrans.client_key' => 'SB-client', 'services.midtrans.is_production' => false]);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 20]);

        $this->cs = $this->staff('customer-service');
        $this->admin = $this->staff('store-admin');
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    public function test_the_form_estimate_names_the_original_method_only_when_midtrans_can_refund_it(): void
    {
        $method = function (string $paymentType) {
            $order = $this->approved($paymentType)->order;

            return $this->postJson('/api/v1/refunds/estimate', ['order_number' => $order->order_number, 'contact' => 'budi@example.com', 'reason_type' => 'damaged', 'items' => [['id' => 1, 'quantity' => 1]]])->assertOk()->json('data.method');
        };

        $this->assertNull($method('qris'));
        $this->enable();
        $this->assertSame('qris', $method('qris'));
        $this->assertNull($method('bank_transfer'));
    }

    private function enable(): void
    {
        Setting::where('key', 'refund.auto_refund_enabled')->update(['value' => '1']);
    }

    /** Pesanan diterima dan dibayar dengan metode tertentu, lalu satu barang diajukan, diperiksa CS, dan disetujui Admin Toko. */
    private function approved(string $paymentType = 'qris', string $choice = 'refund'): Refund
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 2])->assertOk();
        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji', 'customer_email' => 'budi@example.com', 'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt', 'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        $order = Order::where('public_ref', $ref)->firstOrFail();
        $order->forceFill(['status' => Order::COMPLETED, 'payment_status' => 'paid', 'paid_at' => now()->subDays(2)])->save();
        PaymentEvent::create(['order_id' => $order->id, 'transaction_id' => 'trx-'.$order->id, 'transaction_status' => 'settlement', 'payment_type' => $paymentType, 'gross_amount' => $order->total, 'payload' => []]);

        $this->openForm($order);
        $this->withHeader('Idempotency-Key', 'rf-'.str()->random(16))->postJson('/api/v1/refunds', [
            'order_number' => $order->order_number, 'contact' => 'budi@example.com', 'reason_type' => 'damaged', 'customer_choice' => $choice, 'evidence_count' => 1,
            'description' => 'Kemasan penyok dan kue hancur saat tiba.', 'items' => [['id' => 1, 'quantity' => 1]], 'terms' => true,
        ])->assertCreated();
        $refund = Refund::latest('id')->firstOrFail();

        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/evidence", ['result' => 'received', 'channel' => 'website', 'note' => 'Lengkap'])->assertOk();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/approve", ['approved_amount' => 40000, 'note' => 'Sebagian masih utuh'])->assertOk();

        return $refund->fresh();
    }

    /** Barang rusak wajib kembali dan diperiksa Gudang dulu (D-270). */
    private function goodsArrive(Refund $refund): void
    {
        $this->actingAs($this->staff('warehouse'))->postJson("/api/v1/admin/refunds/{$refund->public_ref}/received", ['condition' => 'good'])->assertOk();
    }

    private function detail(Refund $refund): array
    {
        return $this->actingAs($this->cs)->getJson("/api/v1/admin/refunds/{$refund->public_ref}")->assertOk()->json('data');
    }

    public function test_default_is_off_and_the_refund_stays_manual(): void
    {
        Http::fake();
        $refund = $this->approved();

        $this->assertFalse($this->detail($refund)['auto_refund_available']);
        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/auto-refund")->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertSame(Refund::APPROVED, $refund->fresh()->status);
    }

    public function test_qris_refunds_the_approved_amount_once_with_the_refund_number_as_key(): void
    {
        $this->enable();
        Http::fake([self::REFUND_URL => Http::response(['status_code' => '200', 'transaction_status' => 'partial_refund'])]);
        $refund = $this->approved('qris');
        $order = $refund->order;

        $this->assertFalse($this->detail($refund)['auto_refund_available']);
        $this->actingAs($this->staff('marketing'))->postJson("/api/v1/admin/refunds/{$refund->public_ref}/auto-refund")->assertForbidden();
        // Sebelum barang diperiksa Gudang, Midtrans tidak dipanggil.
        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/auto-refund")->assertUnprocessable()->assertJsonValidationErrors('refund');
        Http::assertNothingSent();
        $this->goodsArrive($refund);
        $this->assertTrue($this->detail($refund)['auto_refund_available']);
        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/auto-refund")->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn ($sent) => str_ends_with($sent->url(), "/v2/{$order->order_number}/refund") && $sent['refund_key'] === $refund->refund_number && $sent['amount'] === $refund->totalRefund() && $refund->totalRefund() > 40000);
        $refund->refresh();
        $this->assertSame([Refund::REFUNDED, 'midtrans', 'done'], [$refund->status, $refund->refund_method, $refund->auto_refund_status]);
        // Per barang: status pesanan tidak berubah.
        $this->assertSame([Order::COMPLETED, 'paid'], [$order->fresh()->status, $order->fresh()->payment_status]);

        // Klik kedua tidak mengirim refund lagi.
        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/auto-refund")->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_a_failed_refund_keeps_the_manual_transfer_open(): void
    {
        $this->enable();
        Http::fake([self::REFUND_URL => Http::response(['status_code' => '412', 'status_message' => 'Merchant cannot modify the status of the transaction'])]);
        $refund = $this->approved('gopay');
        $this->goodsArrive($refund);

        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/auto-refund")->assertUnprocessable();
        $refund->refresh();
        $this->assertSame([Refund::APPROVED, 'failed'], [$refund->status, $refund->auto_refund_status]);
        $this->assertStringContainsString('cannot modify', $refund->auto_refund_error);

        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/refunded", ['reference' => 'TRF-1'])->assertOk();
        $this->assertSame('manual_transfer', $refund->fresh()->refund_method);
    }

    public function test_a_lost_answer_is_done_only_when_midtrans_lists_this_refund_with_the_same_amount(): void
    {
        $this->enable();
        $refund = $this->approved('qris');
        $this->goodsArrive($refund);
        $amount = $refund->fresh()->totalRefund();
        $listed = fn (string $key, int $value) => ['status_code' => '200', 'transaction_status' => 'partial_refund', 'refunds' => [['refund_key' => $key, 'refund_amount' => "{$value}.00"]]];
        Http::fake([
            self::REFUND_URL => Http::sequence()->pushFailedConnection('timeout')->pushFailedConnection('timeout')->pushFailedConnection('timeout'),
            'api.sandbox.midtrans.com/v2/*/status' => Http::sequence()->push($listed('REFUND-LAIN', $amount))->push($listed($refund->refund_number, $amount - 1))->push($listed($refund->refund_number, $amount)),
        ]);
        $url = "/api/v1/admin/refunds/{$refund->public_ref}/auto-refund";

        // Refund lain di transaksi yang sama, atau jumlah yang berbeda, bukan bukti dana pengajuan ini sudah kembali.
        foreach (range(1, 2) as $try) {
            $this->actingAs($this->cs)->postJson($url)->assertUnprocessable();
            $this->assertStringContainsString('Hasil belum pasti', $refund->fresh()->auto_refund_error);
        }

        $this->actingAs($this->cs)->postJson($url)->assertOk();
        $this->assertSame([Refund::REFUNDED, 'midtrans', 'done'], [$refund->fresh()->status, $refund->fresh()->refund_method, $refund->fresh()->auto_refund_status]);
    }

    public function test_virtual_accounts_and_non_refund_choices_are_not_offered(): void
    {
        $this->enable();
        Http::fake();

        $this->assertFalse($this->detail($this->approved('bank_transfer'))['auto_refund_available']);
        $this->assertFalse($this->detail($this->approved('qris', 'voucher'))['auto_refund_available']);
        Http::assertNothingSent();
    }

    // ---------- keterangan dana dan cek status (D-290) ----------

    /** Isi jawaban API Status yang memuat refund pengajuan ini. */
    private function listed(Refund $refund): array
    {
        return ['status_code' => '200', 'transaction_status' => 'partial_refund', 'refunds' => [['refund_key' => $refund->refund_number, 'refund_amount' => $refund->totalRefund().'.00']]];
    }

    private function check(Refund $refund, ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/refund-status");
    }

    /** Refund QRIS yang jawabannya hilang: hasilnya belum pasti. */
    private function uncertain(array $statuses): Refund
    {
        $this->enable();
        $refund = $this->approved('qris');
        $this->goodsArrive($refund);
        $answers = Http::sequence()->push(['status_code' => '200', 'transaction_status' => 'settlement']);
        foreach ($statuses as $status) {
            $answers->push($status === 'listed' ? $this->listed($refund->fresh()) : $status);
        }
        Http::fake([self::REFUND_URL => Http::sequence()->pushFailedConnection('timeout'), self::STATUS_URL => $answers]);
        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/auto-refund")->assertUnprocessable();

        return $refund->fresh();
    }

    public function test_payout_state_follows_the_goods_the_attempt_and_the_result(): void
    {
        $this->enable();
        Http::fake([self::REFUND_URL => Http::sequence()->push(['status_code' => '412', 'status_message' => 'Ditolak'])->push(['status_code' => '200', 'transaction_status' => 'partial_refund']), self::STATUS_URL => Http::response(['status_code' => '200', 'transaction_status' => 'settlement'])]);
        $refund = $this->approved('qris');
        $payout = fn () => $this->detail($refund)['payout'];

        $this->assertSame(['midtrans', 'waiting_goods', false], [$payout()['method'], $payout()['state'], $payout()['can_check']]);
        $this->goodsArrive($refund);
        $this->assertSame('ready', $payout()['state']);
        $this->assertSame(['approved', 'goods', 'sent', 'done'], array_column($payout()['steps'], 'key'));
        $this->assertNull($payout()['steps'][2]['at']);
        $this->assertSame(['order_id' => $refund->order->order_number, 'transaction_id' => 'trx-'.$refund->order_id, 'refund_key' => $refund->refund_number, 'payment_type' => 'qris'], $payout()['midtrans']);

        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/auto-refund")->assertUnprocessable();
        $this->assertSame('failed', $payout()['state']);
        $this->assertNotNull($payout()['steps'][2]['at']);

        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/auto-refund")->assertOk();
        $this->assertSame(['midtrans', 'done'], [$payout()['method'], $payout()['state']]);
    }

    public function test_manual_and_non_refund_payouts_never_mention_midtrans(): void
    {
        $this->enable();
        Http::fake();

        $manual = $this->approved('bank_transfer');
        $payout = $this->detail($manual)['payout'];
        $this->assertSame(['manual', null, false, 'manual'], [$payout['method'], $payout['midtrans'], $payout['can_check'], $payout['arrival']]);
        $this->assertNotContains('sent', array_column($payout['steps'], 'key'));
        $this->check($manual)->assertUnprocessable();

        $voucher = $this->approved('qris', 'voucher');
        $this->assertNull($this->detail($voucher)['payout']);
        $this->check($voucher)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_status_check_completes_an_uncertain_refund_once_and_never_sends_a_refund(): void
    {
        Mail::fake();
        $refund = $this->uncertain([['status_code' => '200', 'transaction_status' => 'settlement'], 'listed', 'listed']);
        $this->assertSame('check', $this->detail($refund)['payout']['state']);

        // Belum tercatat: tidak ada yang berubah selain jejak pengecekan.
        $this->check($refund)->assertOk()->assertJsonPath('data.outcome', 'not_found');
        $this->assertSame([Refund::APPROVED, 'failed'], [$refund->fresh()->status, $refund->fresh()->auto_refund_status]);
        $this->assertSame(['settlement', 'not_found'], [$this->detail($refund)['payout']['last_check']['status'], $this->detail($refund)['payout']['last_check']['outcome']]);

        $this->check($refund)->assertOk()->assertJsonPath('data.outcome', 'completed');
        $this->assertSame([Refund::REFUNDED, 'midtrans', 'done', null], [$refund->fresh()->status, $refund->fresh()->refund_method, $refund->fresh()->auto_refund_status, $refund->fresh()->auto_refund_error]);
        $refundedAt = $refund->fresh()->refunded_at;

        $this->travel(5)->minutes();
        $this->check($refund)->assertOk()->assertJsonPath('data.outcome', 'returned');
        $this->assertEquals($refundedAt, $refund->fresh()->refunded_at);
        $this->assertSame(1, $refund->histories()->where('to_status', Refund::REFUNDED)->count());
        $this->assertSame(1, AuditLog::where('action', 'refund.item_auto_done')->count());
        $this->assertSame(3, AuditLog::where('action', 'refund.status_checked')->where('actor_user_id', $this->cs->id)->count());
        $this->assertCount(1, Http::recorded(fn ($sent) => str_ends_with($sent->url(), '/refund')));
    }

    public function test_status_check_flags_a_manual_transfer_that_midtrans_also_returned(): void
    {
        $refund = $this->uncertain(['listed']);
        $this->actingAs($this->cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/refunded", ['reference' => 'TRF-1'])->assertOk();

        $this->check($refund)->assertOk()->assertJsonPath('data.outcome', 'double');
        $this->assertSame('manual_transfer', $refund->fresh()->refund_method);
    }

    public function test_status_check_reports_an_unreachable_midtrans(): void
    {
        $refund = $this->uncertain([['status_code' => '404']]);

        $this->check($refund)->assertOk()->assertJsonPath('data.outcome', 'unknown');
        $this->assertSame(Refund::APPROVED, $refund->fresh()->status);
    }

    public function test_status_check_is_for_the_refund_processor_only_and_is_rate_limited(): void
    {
        $refund = $this->uncertain(array_fill(0, 10, ['status_code' => '200', 'transaction_status' => 'settlement']));

        foreach (['store-admin', 'owner', 'warehouse', 'marketing'] as $role) {
            $this->check($refund, $this->staff($role))->assertForbidden();
        }
        foreach (range(1, 10) as $i) {
            $this->check($refund)->assertOk();
        }
        $this->check($refund)->assertTooManyRequests();
    }

    public function test_customer_sees_amount_destination_and_arrival_without_transaction_numbers(): void
    {
        $refund = $this->uncertain([]);
        $order = $refund->order;
        PaymentEvent::where('order_id', $order->id)->update(['payload' => json_encode(['transaction_type' => 'off-us'])]);
        $this->app['auth']->forgetGuards();
        $url = "/api/v1/orders/{$order->public_ref}";

        $response = $this->withSession(["order_access.{$order->public_ref}" => true])->getJson($url)->assertOk();
        $this->assertSame(['state' => 'processing', 'total' => $refund->totalRefund(), 'to' => 'qris', 'arrival' => 'qris_off', 'at' => null], $response->json('data.returns.0.detail.payout'));
        $this->assertStringNotContainsString('trx-', $response->content());
        $this->assertStringNotContainsString('dashboard Midtrans', $response->content());

        // Tautan pesan (D-272) dan orang lain tidak melihat keterangan dana.
        $this->flushSession();
        $this->withSession(["order_view.{$order->public_ref}" => true])->getJson($url)->assertOk()->assertJsonPath('data.returns.0.detail', null);
        $this->flushSession();
        $this->getJson($url)->assertNotFound();
    }

    public function test_every_payout_key_has_text_in_both_languages(): void
    {
        foreach (['id', 'en'] as $locale) {
            foreach (['credit_card', 'qris', 'gopay', 'shopeepay', 'manual'] as $to) {
                $this->assertTrue(trans()->hasForLocale("store.pages.order.payout.to.{$to}", $locale), "to.{$to} {$locale}");
            }
            foreach (['credit_card', 'qris', 'qris_on', 'qris_off', 'gopay', 'shopeepay', 'manual'] as $arrival) {
                $this->assertTrue(trans()->hasForLocale("store.pages.order.payout.arrival.{$arrival}", $locale), "arrival.{$arrival} {$locale}");
            }
            foreach (['review', 'waiting_goods', 'processing', 'done'] as $state) {
                $this->assertTrue(trans()->hasForLocale("store.pages.order.payout.state.{$state}", $locale), "state.{$state} {$locale}");
            }
            foreach (['subject', 'status', 'next'] as $part) {
                $this->assertTrue(trans()->hasForLocale("customer_mail.messages.refund_paid_midtrans.{$part}", $locale), "email {$part} {$locale}");
            }
        }
    }

    public function test_staff_are_told_to_use_midtrans_only_when_it_applies(): void
    {
        $this->enable();
        $hint = function (string $paymentType): string {
            $refund = $this->approved($paymentType);
            $refund->forceFill(['status' => Refund::UNDER_REVIEW, 'goods_back_required' => false, 'approved_amount' => null, 'decided_at' => null])->save();
            $refund->returnShipment()->delete();
            app(RefundService::class)->approve($refund->fresh(), 40000, 'Sebagian', $this->admin);

            return json_encode($this->cs->notifications()->get()->pluck('data')->first(fn ($data) => str_contains(json_encode($data), $refund->refund_number) && str_contains(json_encode($data), 'dana menunggu dikembalikan')));
        };

        $this->assertStringContainsString('Kembalikan lewat Midtrans', $hint('qris'));
        $this->assertStringContainsString('transfer manual', $hint('bank_transfer'));
    }
}
