<?php

namespace Tests\Feature;

use App\Http\Middleware\SetStoreContext;
use App\Jobs\SendAppPush;
use App\Jobs\SendCustomerWhatsApp;
use App\Mail\CustomerOrderUpdate;
use App\Models\AppDevice;
use App\Models\CustomerNotification;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\Refund;
use App\Models\ReplyTemplate;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CancellationService;
use App\Services\ConnectionChannels;
use App\Services\CustomerNotifier;
use App\Services\OrderReviewService;
use App\Services\OrderStatusService;
use App\Services\PhoneOtpService;
use App\Services\RefundReturnService;
use App\Services\RefundService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ReplyTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\OpensRefundForm;
use Tests\TestCase;

/**
 * Pesan otomatis ke pelanggan untuk pembatalan dan refund: satu pesan per kejadian, setelah commit, kegagalan kirim tidak
 * menggagalkan proses bisnis, dan WhatsApp mati bawaan.
 */
class CustomerNotificationTest extends TestCase
{
    use OpensRefundForm, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        config(['services.midtrans.server_key' => 'SB-server', 'services.midtrans.client_key' => 'SB-client', 'services.midtrans.is_production' => false]);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 20]);
    }

    /** @param  bool  $verifiedPhone  tamu lolos OTP WhatsApp (penanda customer_phone_verified_at terisi); false = checkout tanpa OTP (D-208) */
    private function order(?string $locale = null, bool $verifiedPhone = false): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 2])->assertOk();

        config(['services.whatsapp.otp_required' => $verifiedPhone]);

        if ($verifiedPhone) {
            $this->withCredentials()->withCookie(PhoneOtpService::DEVICE_COOKIE, app(PhoneOtpService::class)->deviceCookie('+6281234567890')->getValue());
        }

        if ($locale) {
            // Permintaan JSON di tes hanya membawa cookie bila withCredentials; browser selalu mengirimnya (origin sama).
            $this->withCredentials()->withUnencryptedCookie(SetStoreContext::COOKIE, $locale);
        }

        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji', 'customer_email' => 'budi@example.com', 'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Rahasia 99', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt', 'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        return Order::where('public_ref', $ref)->firstOrFail();
    }

    /** Member (email) bila $verifiedPhone false; tamu lolos OTP WhatsApp bila true. Tamu tanpa OTP: paidGuestOrder(). */
    private function paidOrder(bool $verifiedPhone = false): Order
    {
        $order = $verifiedPhone ? $this->order(verifiedPhone: true) : $this->memberOrder();
        app(OrderStatusService::class)->markPaid($order);

        return $order->fresh();
    }

    /** Tamu tanpa OTP (D-208): kabar lewat email isian checkout. */
    private function paidGuestOrder(): Order
    {
        $order = $this->order();
        app(OrderStatusService::class)->markPaid($order);

        return $order->fresh();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * Pengajuan lama untuk pesanan belum dibayar masih bisa ada di database (jalur ini ditutup 24 Nov 2026), jadi statusnya
     * dipinjam sebentar supaya submit() menerima. Pesanan dibayar diajukan apa adanya.
     */
    private function submitAnyStatus(Order $order): OrderCancellationRequest
    {
        $status = $order->status;
        $order->forceFill(['status' => Order::PAID])->save();
        $request = app(CancellationService::class)->submit($order, ['reason' => 'Salah pesan', 'channel' => 'whatsapp']);
        $order->forceFill(['status' => $status])->save();

        return $request;
    }

    private function validatedRequest(Order $order): OrderCancellationRequest
    {
        $service = app(CancellationService::class);
        $request = $this->submitAnyStatus($order);

        return $service->validateRequest($request, $this->staff('customer-service'));
    }

    /** @return list<string> */
    private function queuedKeys(): array
    {
        return Mail::queued(CustomerOrderUpdate::class)->map(fn (CustomerOrderUpdate $mail) => $mail->messageKey)->values()->all();
    }

    private function completedRefund(Order $order, string $key = 'refund-key-1'): Refund
    {
        $this->openForm($order)->forceFill(['status' => Order::COMPLETED])->save();

        return app(RefundService::class)->submit([
            'order_number' => $order->order_number, 'contact' => $order->customer_email, 'reason_type' => 'damaged', 'customer_choice' => 'refund', 'description' => 'Kemasan penyok',
            'contact_preference' => 'whatsapp', 'items' => [['id' => 1, 'quantity' => 1]],
        ], $key, '127.0.0.1', 'test')['refund'];
    }

    public function test_member_unpaid_self_cancel_sends_one_email_with_only_safe_fields(): void
    {
        Mail::fake();
        $order = $this->memberOrder();

        app(CancellationService::class)->cancelUnpaid($order);

        Mail::assertQueuedCount(1);
        Mail::assertQueued(CustomerOrderUpdate::class, fn (CustomerOrderUpdate $mail) => $mail->hasTo('member@example.com')
            && $mail->messageKey === 'cancelled_unpaid' && $mail->orderNumber === $order->order_number && $mail->locale === 'id');

        $html = (new CustomerOrderUpdate('cancelled_unpaid', $order->order_number))->render();
        $this->assertStringContainsString($order->order_number, $html);
        $this->assertStringNotContainsString('Jl. Rahasia', $html);
        $this->assertStringNotContainsString('budi@example.com', $html);
    }

    public function test_paid_cancellation_flow_sends_one_email_per_customer_step(): void
    {
        Mail::fake();
        $request = $this->validatedRequest($this->paidOrder());
        $service = app(CancellationService::class);

        $approved = $service->approveByStore($request, $this->staff('store-admin'));
        $service->markRefunded($approved, $this->staff('store-admin'));

        // Diajukan, disetujui (dana menunggu), dana dikembalikan; validasi CS tidak mengirim pesan.
        $this->assertSame(['cancellation_submitted', 'cancellation_refund_pending', 'cancellation_refunded'], $this->queuedKeys());
    }

    public function test_member_unpaid_cancellation_approved_by_store_uses_the_no_refund_message(): void
    {
        Mail::fake();
        $request = $this->validatedRequest($this->memberOrder());

        app(CancellationService::class)->approveByStore($request, $this->staff('store-admin'));

        $this->assertSame(['cancellation_submitted', 'cancellation_approved'], $this->queuedKeys());
    }

    public function test_rejection_sends_one_email_without_the_staff_reason(): void
    {
        Mail::fake();
        $request = $this->validatedRequest($this->paidOrder());

        app(CancellationService::class)->reject($request, 'Catatan internal gudang', $this->staff('store-admin'));

        $this->assertSame(['cancellation_submitted', 'cancellation_rejected'], $this->queuedKeys());
        $mail = Mail::queued(CustomerOrderUpdate::class)->last();
        $this->assertStringNotContainsString('Catatan internal', $mail->render());
    }

    public function test_auto_refund_on_approval_sends_only_the_refunded_message(): void
    {
        Mail::fake();
        Setting::where('key', 'cancellation.auto_refund_enabled')->update(['value' => '1']);
        Http::fake(['api.sandbox.midtrans.com/v2/*/refund' => Http::response(['status_code' => '200', 'transaction_status' => 'refund'])]);
        $order = $this->paidOrder();
        PaymentEvent::create(['order_id' => $order->id, 'transaction_id' => 'trx-1', 'transaction_status' => 'settlement', 'payment_type' => 'qris', 'gross_amount' => $order->total, 'payload' => []]);
        $request = $this->validatedRequest($order);

        $approved = app(CancellationService::class)->approveByStore($request, $this->staff('store-admin'));

        $this->assertSame(OrderCancellationRequest::REFUNDED, $approved->status);
        $this->assertSame(['cancellation_submitted', 'cancellation_refunded'], $this->queuedKeys());
    }

    public function test_refund_flow_sends_one_email_per_step_and_a_replayed_submit_sends_nothing(): void
    {
        Mail::fake();
        $order = $this->paidOrder();
        $refund = $this->completedRefund($order);
        $this->completedRefund($order); // kiriman ulang dengan Idempotency-Key yang sama
        $service = app(RefundService::class);
        $cs = $this->staff('customer-service');

        $service->recordEvidence($refund, 'received', 'whatsapp', 'Video lengkap', $cs);
        $service->approve($refund, $refund->requested_amount, null, $this->staff('owner'));
        app(RefundReturnService::class)->receive($refund, 'good', null, $cs);
        $service->markRefunded($refund, 'TRF-001', null, $cs);

        $this->assertSame(['refund_submitted', 'refund_send_back', 'refund_paid_manual_transfer'], $this->queuedKeys());
        $this->assertSame($refund->refund_number, Mail::queued(CustomerOrderUpdate::class)->first()->reference);
    }

    public function test_return_and_exchange_emails_say_return_not_refund(): void
    {
        Mail::fake();
        $refund = $this->completedRefund($this->paidOrder());
        $service = app(RefundService::class);
        $cs = $this->staff('customer-service');

        $service->recordEvidence($refund, 'received', 'whatsapp', 'Video lengkap', $cs);
        $service->choose($refund, 'voucher', null, $cs);
        $service->approve($refund->fresh(), $refund->requested_amount, null, $this->staff('owner'));
        app(RefundReturnService::class)->receive($refund->fresh(), 'good', null, $cs);
        $service->markRefunded($refund->fresh(), 'VCR-001', null, $cs);

        // Diajukan sebagai refund, lalu pelanggan memilih voucher: pesan berikutnya memakai teks retur.
        $this->assertSame(['refund_submitted', 'refund_send_back', 'refund_paid_voucher'], $this->queuedKeys());
        $subjects = DB::table('customer_notifications')->orderBy('id')->pluck('message')->map(fn ($m) => __("customer_mail.messages.{$m}.subject", ['ref' => 'RF', 'order' => 'TF'], 'id'));
        $this->assertSame(['Pengajuan refund RF diterima', 'Pengajuan RF disetujui, barang perlu dikirim balik', 'Voucher pengganti retur RF sudah diberikan'], $subjects->all());
    }

    public function test_a_return_chosen_in_the_form_is_confirmed_as_a_return(): void
    {
        Mail::fake();
        $order = $this->paidOrder();
        $this->openForm($order)->forceFill(['status' => Order::COMPLETED])->save();

        app(RefundService::class)->submit([
            'order_number' => $order->order_number, 'contact' => $order->customer_email, 'reason_type' => 'wrong_item', 'customer_choice' => 'resend', 'description' => 'Isinya bukan pesanan saya',
            'contact_preference' => 'whatsapp', 'items' => [['id' => 1, 'quantity' => 1]],
        ], 'return-key-1', '127.0.0.1', 'test');

        $this->assertSame(['return_submitted'], $this->queuedKeys());
    }

    public function test_refund_rejection_sends_one_email(): void
    {
        Mail::fake();
        $refund = $this->completedRefund($this->paidOrder());

        app(RefundService::class)->reject($refund, 'Video tidak jelas', $this->staff('owner'));

        $this->assertSame(['refund_submitted', 'refund_rejected'], $this->queuedKeys());
    }

    public function test_the_same_event_is_never_sent_twice(): void
    {
        Mail::fake();
        $request = $this->validatedRequest($this->paidOrder());
        $notifier = app(CustomerNotifier::class);

        $notifier->cancellation($request, 'submitted');
        $notifier->cancellation($request, 'submitted');

        $this->assertSame(['cancellation_submitted'], $this->queuedKeys());
        $this->assertSame(1, DB::table('customer_notifications')->where('event_key', "cancellation:{$request->request_number}:submitted")->count());
    }

    public function test_a_send_failure_does_not_undo_the_cancellation_and_logs_no_personal_data(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('550 rejected budi@example.com'));
        $order = $this->memberOrder();

        $cancelled = app(CancellationService::class)->cancelUnpaid($order);

        $this->assertSame(Order::CANCELLED, $cancelled->fresh()->status);
        $this->assertSame('failed', DB::table('customer_notifications')->where('order_id', $order->id)->value('status'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'Customer notification failed'
            && ! str_contains(json_encode($context), 'budi@example.com'));
    }

    public function test_a_failed_refund_send_does_not_undo_the_refund(): void
    {
        $refund = $this->completedRefund($this->paidOrder());
        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));

        app(RefundService::class)->reject($refund, 'Video tidak jelas', $this->staff('owner'));

        $this->assertSame(Refund::REJECTED, $refund->fresh()->status);
    }

    public function test_order_without_email_is_skipped_without_error(): void
    {
        Mail::fake();
        $order = $this->memberOrder();
        $order->forceFill(['customer_email' => ''])->save();

        app(CancellationService::class)->cancelUnpaid($order->fresh());

        Mail::assertNothingQueued();
        $this->assertSame('skipped', DB::table('customer_notifications')->where('order_id', $order->id)->value('status'));
        $this->assertSame(Order::CANCELLED, $order->fresh()->status);
    }

    public function test_nothing_is_sent_when_the_business_transaction_rolls_back(): void
    {
        Mail::fake();
        $order = $this->memberOrder();

        try {
            DB::transaction(function () use ($order) {
                app(CustomerNotifier::class)->orderCancelled($order);

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }

        Mail::assertNothingQueued();
        $this->assertSame(0, DB::table('customer_notifications')->count());
    }

    public function test_store_language_from_checkout_is_used_for_the_email(): void
    {
        Mail::fake();
        $order = $this->memberOrder('en');
        $this->assertSame('en', $order->locale);

        app(CancellationService::class)->cancelUnpaid($order);

        Mail::assertQueued(CustomerOrderUpdate::class, fn (CustomerOrderUpdate $mail) => $mail->locale === 'en');
        $this->assertStringContainsString('has been cancelled', (new CustomerOrderUpdate('cancelled_unpaid', $order->order_number))->locale('en')->render());
    }

    public function test_whatsapp_is_off_by_default_and_sends_nothing(): void
    {
        Mail::fake();
        Http::fake();
        config(['services.whatsapp.token' => 'token', 'services.whatsapp.phone_number_id' => '123']);
        Setting::where('key', 'notifications.customer_whatsapp_template')->update(['value' => 'order_update']);

        app(CancellationService::class)->cancelUnpaid($this->order());

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('customer_notifications')->where('channel', 'whatsapp')->count());
    }

    public function test_guest_gets_nothing_when_the_whatsapp_template_is_empty(): void
    {
        Mail::fake();
        Http::fake();
        config(['services.whatsapp.token' => 'token', 'services.whatsapp.phone_number_id' => '123']);
        Setting::where('key', 'connection.channels')->update(['value' => 'both']);
        // Migrasi 2026_11_30_000010 mengisi nama template; tes ini butuh template kosong.
        Setting::where('key', 'notifications.customer_whatsapp_template')->update(['value' => null]);

        $this->submitAnyStatus($this->paidOrder(verifiedPhone: true));

        // Tamu WhatsApp saja (D-160): tanpa template tidak ada email pengganti.
        Http::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame(0, DB::table('customer_notifications')->count());
    }

    public function test_whatsapp_uses_the_template_name_from_settings_when_switched_on(): void
    {
        Mail::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        config(['services.whatsapp.token' => 'token', 'services.whatsapp.phone_number_id' => '123']);
        Setting::where('key', 'connection.channels')->update(['value' => 'both']);
        Setting::where('key', 'notifications.customer_whatsapp_template')->update(['value' => 'order_update']);
        $order = $this->paidOrder(verifiedPhone: true);

        $this->submitAnyStatus($order);

        // Tamu terverifikasi: WhatsApp saja, tanpa email.
        Mail::assertNothingQueued();
        Http::assertSentCount(1);
        Http::assertSent(fn ($sent) => $sent['template']['name'] === 'order_update' && $sent['to'] === '6281234567890'
            && $sent['template']['components'][0]['parameters'][0]['text'] === $order->order_number);
    }

    public function test_guest_without_email_gets_whatsapp_even_without_otp(): void
    {
        Mail::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        config(['services.whatsapp.token' => 'token', 'services.whatsapp.phone_number_id' => '123']);
        Setting::where('key', 'connection.channels')->update(['value' => 'both']);
        Setting::where('key', 'notifications.customer_whatsapp_template')->update(['value' => 'order_update']);
        $order = $this->paidGuestOrder();
        $order->forceFill(['customer_email' => ''])->save();

        $this->submitAnyStatus($order->fresh());

        $this->assertSame(['order_paid'], $this->queuedKeys()); // sebelum emailnya dikosongkan
        Http::assertSentCount(1);
        Http::assertSent(fn ($sent) => $sent['to'] === '6281234567890');
    }

    public function test_every_message_renders_in_both_languages_with_the_check_link(): void
    {
        $keys = array_keys((require base_path('lang/id/customer_mail.php'))['messages']);
        $this->assertSame($keys, array_keys((require base_path('lang/en/customer_mail.php'))['messages']));

        foreach (['id', 'en'] as $locale) {
            foreach ($keys as $key) {
                $html = (new CustomerOrderUpdate($key, 'TF-TEST-1', 'RF2611-000001'))->locale($locale)->render();

                $this->assertStringNotContainsString('customer_mail.', $html, "{$key} {$locale}");
                $this->assertStringContainsString('TF-TEST-1', $html);
                // Pesan boleh memakai tautan sendiri (pengingat ulasan member ke Penilaian Saya); selainnya Cek Pesanan.
                $path = (require base_path("lang/{$locale}/customer_mail.php"))['messages'][$key]['path'] ?? '/cek-pesanan';
                $this->assertStringContainsString("{$path}?lang={$locale}", $html);
            }
        }
    }

    public function test_email_status_becomes_sent_when_the_mail_is_actually_delivered(): void
    {
        $order = $this->memberOrder();

        app(CancellationService::class)->cancelUnpaid($order);

        $this->assertSame('sent', CustomerNotification::where('order_id', $order->id)->where('channel', 'mail')->value('status'));
    }

    public function test_a_failed_queue_job_marks_the_row_failed_and_keeps_no_error_text(): void
    {
        Mail::fake();
        $order = $this->memberOrder();
        app(CancellationService::class)->cancelUnpaid($order);
        $row = CustomerNotification::where('order_id', $order->id)->firstOrFail();

        (new CustomerOrderUpdate($row->message, $order->order_number, null, $row->id))->failed(new RuntimeException('550 budi@example.com rejected'));

        $row->refresh();
        $this->assertSame('failed', $row->status);
        $this->assertSame('RuntimeException', $row->error);
    }

    public function test_late_payment_refund_sends_one_email(): void
    {
        Mail::fake();
        $order = $this->memberOrder();
        $order->forceFill(['status' => Order::EXPIRED, 'payment_status' => 'expired'])->save();
        PaymentEvent::create(['order_id' => $order->id, 'transaction_id' => 'trx-'.$order->id, 'transaction_status' => 'settlement', 'gross_amount' => (int) $order->total, 'payload' => []]);

        app(CancellationService::class)->markLatePaymentRefunded($order->fresh(), 'Transfer ref 123', $this->staff('store-admin'));

        $this->assertSame(['late_payment_refunded'], $this->queuedKeys());
    }

    public function test_incomplete_evidence_asks_the_customer_to_resend_without_the_staff_note_and_can_repeat(): void
    {
        Mail::fake();
        $refund = $this->completedRefund($this->paidOrder());
        $service = app(RefundService::class);
        $cs = $this->staff('customer-service');

        $service->recordEvidence($refund, 'insufficient', 'whatsapp', 'Resi tidak terlihat, catatan internal', $cs);
        $service->recordEvidence($refund, 'insufficient', 'whatsapp', 'Masih kurang jelas', $cs);

        $this->assertSame(['refund_submitted', 'refund_evidence_insufficient', 'refund_evidence_insufficient'], $this->queuedKeys());
        $this->assertStringNotContainsString('catatan internal', Mail::queued(CustomerOrderUpdate::class)->last()->render());
    }

    public function test_whatsapp_job_carries_only_an_id_never_the_token_or_the_number(): void
    {
        Mail::fake();
        Queue::fake();
        config(['services.whatsapp.token' => 'secret-token-xyz', 'services.whatsapp.phone_number_id' => '123']);
        Setting::where('key', 'connection.channels')->update(['value' => 'both']);
        Setting::where('key', 'notifications.customer_whatsapp_template')->update(['value' => 'order_update']);

        $this->submitAnyStatus($this->paidOrder(verifiedPhone: true));

        Queue::assertPushed(SendCustomerWhatsApp::class, function (SendCustomerWhatsApp $job) {
            $payload = serialize($job);

            return ! str_contains($payload, 'secret-token-xyz') && ! str_contains($payload, '6281234567890') && ! str_contains($payload, '081234567890');
        });
    }

    public function test_a_whatsapp_job_failure_marks_the_row_failed(): void
    {
        $order = $this->order();
        $row = CustomerNotification::create(['order_id' => $order->id, 'event_key' => 'order:X:cancelled', 'channel' => 'whatsapp', 'message' => 'cancelled_unpaid', 'status' => 'queued']);

        (new SendCustomerWhatsApp($row->id))->failed(new RuntimeException('secret'));

        $this->assertSame('failed', $row->fresh()->status);
    }

    public function test_cs_lists_and_resends_a_failed_email_and_it_is_audited(): void
    {
        Mail::fake();
        $refund = $this->completedRefund($this->paidOrder());
        $row = CustomerNotification::where('event_key', "refund:{$refund->refund_number}:submitted")->firstOrFail();
        $row->forceFill(['status' => 'failed', 'error' => 'Exception'])->save();
        $cs = $this->staff('customer-service');

        $list = $this->actingAs($cs)->getJson("/api/v1/admin/refunds/{$refund->public_ref}/customer-emails")->assertOk()->json('data.notifications');
        $this->assertSame($row->public_id, $list[0]['id']);
        $this->assertTrue($list[0]['can_resend']);
        $this->assertStringNotContainsString('@', json_encode($list));

        $this->actingAs($cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/customer-notifications/{$row->public_id}/resend")->assertOk();

        Mail::assertQueuedCount(2);
        $this->assertSame('queued', $row->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer_notification.resent', 'actor_user_id' => $cs->id]);
    }

    public function test_resend_is_refused_for_a_sent_row_of_another_target_and_for_staff_without_the_permission(): void
    {
        Mail::fake();
        $refund = $this->completedRefund($this->paidOrder());
        $other = $this->completedRefund($this->paidOrder(verifiedPhone: true), 'refund-key-2');
        $row = CustomerNotification::where('event_key', "refund:{$refund->refund_number}:submitted")->firstOrFail();
        $row->forceFill(['status' => 'failed'])->save();

        $this->actingAs($this->staff('customer-service'))->postJson("/api/v1/admin/refunds/{$other->public_ref}/customer-notifications/{$row->public_id}/resend")->assertNotFound();
        $this->actingAs($this->staff('warehouse'))->postJson("/api/v1/admin/refunds/{$refund->public_ref}/customer-notifications/{$row->public_id}/resend")->assertForbidden();

        $row->forceFill(['status' => 'queued'])->save();
        $this->actingAs($this->staff('customer-service'))->postJson("/api/v1/admin/refunds/{$refund->public_ref}/customer-notifications/{$row->public_id}/resend")->assertStatus(422);
        // Hanya dua email pengajuan awal; tidak satu pun kiriman ulang yang lolos.
        Mail::assertQueuedCount(2);
    }

    public function test_only_the_super_admin_changes_the_connection_master_and_the_template_is_validated(): void
    {
        $this->actingAs($this->staff('store-admin'))->patchJson('/api/v1/admin/settings/connection.channels', ['value' => 'both'])->assertForbidden();

        $super = $this->staff('super-admin');
        $this->actingAs($super)->patchJson('/api/v1/admin/settings/notifications.customer_whatsapp_template', ['value' => 'Bad Name!'])->assertStatus(422);
        $this->actingAs($super)->patchJson('/api/v1/admin/settings/notifications.customer_whatsapp_template', ['value' => 'order_update'])->assertOk();
        $this->actingAs($super)->patchJson('/api/v1/admin/settings/connection.channels', ['value' => 'sms'])->assertStatus(422);
    }

    // ---- Aturan saluran (pesan pembatalan dan refund ikut aturan yang sama) ----

    private function whatsappReady(): void
    {
        config(['services.whatsapp.token' => 'token', 'services.whatsapp.phone_number_id' => '123']);
        Setting::where('key', 'connection.channels')->update(['value' => 'both']);
        Setting::where('key', 'notifications.customer_whatsapp_template')->update(['value' => 'order_update']);
        Setting::where('key', 'notifications.customer_whatsapp_shipped_template')->update(['value' => 'order_shipped']);
    }

    private function memberOrder(?string $locale = null): Order
    {
        $member = User::factory()->create(['email' => 'member@example.com']);
        $member->forceFill(['phone' => '+6281299998888', 'phone_verified_at' => now()])->save();
        $this->actingAs($member);

        return $this->order($locale);
    }

    public function test_member_gets_email_and_never_whatsapp(): void
    {
        Mail::fake();
        Http::fake();
        $this->whatsappReady();
        $order = $this->memberOrder();

        $this->submitAnyStatus($order);

        Http::assertNothingSent();
        Mail::assertQueued(CustomerOrderUpdate::class, fn (CustomerOrderUpdate $mail) => $mail->hasTo('member@example.com'));
        $this->assertSame(['mail'], DB::table('customer_notifications')->pluck('channel')->all());
    }

    public function test_member_with_the_store_app_also_gets_one_push_job_and_guests_get_none(): void
    {
        Mail::fake();
        Queue::fake([SendAppPush::class]);
        $order = $this->memberOrder();
        $device = new AppDevice;
        $device->forceFill(['user_id' => $order->user_id, 'installation_id' => 'uji-pemasangan-0001', 'platform' => 'android', 'token' => 'fcm-1', 'token_hash' => AppDevice::hashToken('fcm-1')])->save();

        app(CancellationService::class)->cancelUnpaid($order);
        // Pemicu yang berulang untuk kejadian yang sama tidak mengirim push lagi.
        app(CustomerNotifier::class)->orderCancelled($order->fresh());

        Queue::assertPushed(SendAppPush::class, 1);
        Queue::assertPushed(SendAppPush::class, fn (SendAppPush $job) => $job->userId === $order->user_id && $job->message === 'cancelled_unpaid'
            && $job->params['order'] === $order->order_number && $job->path === '/akun/pesanan');
        Mail::assertQueued(CustomerOrderUpdate::class, 1);

        auth()->logout();
        app(CancellationService::class)->cancelUnpaid($this->order());
        Queue::assertPushed(SendAppPush::class, 1);
    }

    /** D-232: tamu tanpa OTP juga lewat WhatsApp bila WhatsApp siap, tanpa email tambahan. */
    public function test_guest_without_a_verified_number_gets_the_message_on_whatsapp(): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();

        $this->submitAnyStatus($this->paidGuestOrder());

        $this->assertSame(['order_paid'], $this->queuedKeys());
        Queue::assertPushed(SendCustomerWhatsApp::class, 1);
        $this->assertSame(['whatsapp'], DB::table('customer_notifications')->where('message', '!=', 'order_paid')->pluck('channel')->all());
    }

    public function test_guest_without_otp_gets_only_the_guest_messages_by_email(): void
    {
        Mail::fake();
        $service = app(CancellationService::class);
        $admin = $this->staff('store-admin');

        $service->cancelUnpaid($this->order());
        $approved = $service->approveByStore($this->validatedRequest($this->paidGuestOrder()), $admin);
        $service->markRefunded($approved, $admin);

        // Batal belum dibayar, persetujuan, dan dana kembali dikabari CS manual, sama seperti tamu WhatsApp (D-160).
        $this->assertSame(['order_paid', 'cancellation_submitted'], $this->queuedKeys());
    }

    public function test_guest_without_otp_gets_the_waybill_by_email(): void
    {
        Mail::fake();
        $order = $this->paidGuestOrder();

        $this->shipManually($order, 'MAN-011');

        $this->assertSame(['order_paid', 'order_shipped'], $this->queuedKeys());
        Mail::assertQueued(CustomerOrderUpdate::class, fn (CustomerOrderUpdate $mail) => $mail->hasTo('budi@example.com') && $mail->reference === 'MAN-011');
    }

    public function test_refund_messages_follow_the_same_channel_rule(): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();
        $order = $this->paidOrder(verifiedPhone: true);

        $this->completedRefund($order);

        Mail::assertNothingQueued();
        Queue::assertPushed(SendCustomerWhatsApp::class, 1);
        $this->assertSame(['whatsapp'], DB::table('customer_notifications')->pluck('channel')->all());
    }

    // ---- Pesan pesanan diproses + nomor resi ----

    private function shipmentWithoutWaybill(Order $order): Shipment
    {
        app(OrderStatusService::class)->startProcessing($order, $this->staff('store-admin'));

        return $order->shipment()->create(['provider' => 'biteship', 'provider_order_id' => 'bs-1', 'courier_code' => 'jnt', 'service_code' => 'ez', 'status' => 'confirmed', 'shipping_fee' => $order->shipping_fee]);
    }

    private function shipManually(Order $order, string $waybill): void
    {
        $admin = $this->staff('store-admin');
        app(OrderStatusService::class)->arrange($order->fresh(), $admin, 'manual', $waybill);
        app(OrderStatusService::class)->markShipped($order->fresh(), $admin);
    }

    public function test_no_waybill_means_no_message_and_the_first_waybill_sends_exactly_one(): void
    {
        Mail::fake();
        $order = $this->paidOrder();
        $shipment = $this->shipmentWithoutWaybill($order);
        $status = app(OrderStatusService::class);

        $status->applyCarrierUpdate($shipment, 'allocated', null);
        $this->assertSame(Order::SHIPPED, $order->fresh()->status);
        Mail::assertNothingQueued();

        $status->applyCarrierUpdate($shipment, 'picked', 'JX123456');
        $status->applyCarrierUpdate($shipment, 'in_transit', 'JX123456');
        $status->ship($order->fresh(), 'JX999999', $this->staff('store-admin'));

        $this->assertSame(['order_shipped'], $this->queuedKeys());
        $mail = Mail::queued(CustomerOrderUpdate::class)->first();
        $this->assertSame(['JX123456', 'J&T'], [$mail->reference, $mail->courier]);
        $html = $mail->render();
        $this->assertStringContainsString('JX123456', $html);
        $this->assertStringContainsString('J&amp;T', $html);
        $this->assertStringContainsString("/pesanan/{$order->public_ref}/buka?", $html);
        $this->assertStringNotContainsString('Jl. Rahasia', $html);
        $this->assertStringNotContainsString('081234567890', $html);
    }

    public function test_processing_without_a_waybill_sends_nothing(): void
    {
        Mail::fake();
        app(OrderStatusService::class)->startProcessing($this->paidOrder(), $this->staff('store-admin'));

        Mail::assertNothingQueued();
        $this->assertSame(0, DB::table('customer_notifications')->count());
    }

    public function test_manual_waybill_sends_one_message_when_shipped_not_when_processed(): void
    {
        Mail::fake();
        $order = $this->paidOrder();
        $admin = $this->staff('store-admin');

        app(OrderStatusService::class)->arrange($order, $admin, 'manual', 'MAN-001');
        Mail::assertNothingQueued();
        app(OrderStatusService::class)->markShipped($order->fresh(), $admin);

        $this->assertSame(['order_shipped'], $this->queuedKeys());
        $this->assertSame('MAN-001', DB::table('customer_notifications')->value('reference'));
    }

    public function test_verified_guest_gets_the_waybill_on_whatsapp_with_the_shipped_template(): void
    {
        Mail::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $this->whatsappReady();
        $order = $this->order(verifiedPhone: true);
        app(OrderStatusService::class)->markPaid($order);

        $this->shipManually($order, 'MAN-002');

        Mail::assertNothingQueued();
        Http::assertSentCount(1);
        Http::assertSent(function ($sent) use ($order) {
            $values = array_column($sent['template']['components'][0]['parameters'], 'text');

            return $sent['template']['name'] === 'order_shipped' && $sent['to'] === '6281234567890'
                && $values[0] === $order->order_number && $values[1] === 'J&T' && $values[2] === 'MAN-002' && str_contains($values[3], "/pesanan/{$order->public_ref}/buka?") && str_contains($values[3], 'signature=')
                && count($values) === 4;
        });
    }

    public function test_member_gets_the_waybill_by_email(): void
    {
        Mail::fake();
        Http::fake();
        $this->whatsappReady();
        $order = $this->memberOrder();
        app(OrderStatusService::class)->markPaid($order);

        $this->shipManually($order, 'MAN-003');

        Http::assertNothingSent();
        Mail::assertQueued(CustomerOrderUpdate::class, fn (CustomerOrderUpdate $mail) => $mail->hasTo('member@example.com') && $mail->messageKey === 'order_shipped');
    }

    public function test_a_waybill_send_failure_does_not_undo_shipping(): void
    {
        Log::spy();
        $order = $this->paidOrder();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('550 rejected budi@example.com'));

        $this->shipManually($order, 'MAN-004');

        $this->assertSame(Order::SHIPPED, $order->fresh()->status);
        $this->assertSame('MAN-004', $order->fresh()->shipment->waybill_id);
        $this->assertSame('failed', DB::table('customer_notifications')->value('status'));
    }

    // ---- Master koneksi (connection.channels) di atas aturan saluran ----

    /**
     * mode, pembeli, template WhatsApp terisi, saluran yang diharapkan (null = tidak ada pesan).
     *
     * @return array<string, array{string, string, bool, ?string}>
     */
    public static function connectionMatrix(): array
    {
        return [
            'both, tamu terverifikasi' => ['both', 'verified_guest', true, 'whatsapp'],
            'whatsapp, tamu terverifikasi' => ['whatsapp', 'verified_guest', true, 'whatsapp'],
            'email, tamu terverifikasi' => ['email', 'verified_guest', true, null],
            'off, tamu terverifikasi' => ['off', 'verified_guest', true, null],
            'both, tamu terverifikasi, template kosong' => ['both', 'verified_guest', false, null],
            'whatsapp, tamu terverifikasi, template kosong' => ['whatsapp', 'verified_guest', false, null],
            'both, member' => ['both', 'member', true, 'mail'],
            'whatsapp, member' => ['whatsapp', 'member', true, null],
            'email, member' => ['email', 'member', true, 'mail'],
            'off, member' => ['off', 'member', true, null],
            // D-232: tamu tanpa OTP lewat WhatsApp bila siap; email hanya pengganti bila WhatsApp belum siap.
            'both, tamu tanpa penanda' => ['both', 'unverified_guest', true, 'whatsapp'],
            'both, tamu tanpa penanda, template kosong' => ['both', 'unverified_guest', false, 'mail'],
            'email, tamu tanpa penanda' => ['email', 'unverified_guest', true, 'mail'],
            'whatsapp, tamu tanpa penanda' => ['whatsapp', 'unverified_guest', true, 'whatsapp'],
            'off, tamu tanpa penanda' => ['off', 'unverified_guest', true, null],
        ];
    }

    #[DataProvider('connectionMatrix')]
    public function test_channel_rule_follows_the_connection_master(string $mode, string $buyer, bool $template, ?string $expected): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();

        if (! $template) {
            Setting::where('key', 'notifications.customer_whatsapp_template')->update(['value' => null]);
        }

        Setting::updateOrCreate(['key' => ConnectionChannels::KEY], ['value' => $mode, 'type' => 'string', 'group' => 'connection', 'is_public' => false]);
        $order = $buyer === 'member' ? $this->memberOrder() : $this->order(verifiedPhone: $buyer === 'verified_guest');
        app(OrderStatusService::class)->markPaid($order);

        $request = $this->submitAnyStatus($order->fresh());

        $this->assertNotNull($request->fresh(), 'Master koneksi tidak boleh menggagalkan pengajuan batal.');
        $this->assertSame($expected ? [$expected] : [], DB::table('customer_notifications')->where('message', '!=', 'order_paid')->pluck('channel')->all());
        $this->assertSame($expected === 'mail' ? ['cancellation_submitted'] : [], array_values(array_diff($this->queuedKeys(), ['order_paid'])));
        $expected === 'whatsapp' ? Queue::assertPushed(SendCustomerWhatsApp::class, 1) : Queue::assertNotPushed(SendCustomerWhatsApp::class);
    }

    public function test_waybill_message_follows_the_connection_master(): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();
        Setting::updateOrCreate(['key' => ConnectionChannels::KEY], ['value' => 'email', 'type' => 'string', 'group' => 'connection', 'is_public' => false]);
        $order = $this->order(verifiedPhone: true);
        app(OrderStatusService::class)->markPaid($order);

        $this->shipManually($order, 'MAN-010');

        // Mode email: tamu terverifikasi tidak dikirimi apa pun (tamu WhatsApp saja, D-160).
        Queue::assertNotPushed(SendCustomerWhatsApp::class);
        Mail::assertNothingQueued();
        $this->assertSame(0, DB::table('customer_notifications')->count());
    }

    // ---- Pembatalan pesanan belum dibayar: hanya member (email), tamu tidak dikirimi apa pun ----

    public function test_guest_gets_no_message_when_an_unpaid_order_is_cancelled(): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();

        // Batal sendiri dan batal belum dibayar yang disetujui toko, keduanya oleh tamu terverifikasi.
        app(CancellationService::class)->cancelUnpaid($this->order(verifiedPhone: true));
        $request = $this->validatedRequest($this->order(verifiedPhone: true));
        app(CancellationService::class)->approveByStore($request, $this->staff('store-admin'));

        // Hanya pengajuan batal yang terkirim (lewat WhatsApp); tidak ada pesan pembatalan belum dibayar di saluran mana pun.
        Mail::assertNothingQueued();
        Queue::assertPushed(SendCustomerWhatsApp::class, 1);
        $this->assertSame(['cancellation_submitted'], DB::table('customer_notifications')->pluck('message')->all());
    }

    public function test_verified_guest_gets_only_the_submission_on_whatsapp_for_a_paid_cancellation(): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();
        $service = app(CancellationService::class);
        $admin = $this->staff('store-admin');
        $approved = $service->approveByStore($this->validatedRequest($this->paidOrder(verifiedPhone: true)), $admin);
        $service->markRefunded($approved, $admin);
        $service->reject($this->validatedRequest($this->paidOrder(verifiedPhone: true)), 'Catatan internal', $admin);

        // Diajukan (dua kali, dua pesanan) lewat WhatsApp; persetujuan, dana kembali, dan penolakan dikabari CS manual (D-160).
        Mail::assertNothingQueued();
        Queue::assertPushed(SendCustomerWhatsApp::class, 2);
        $this->assertSame(['cancellation_submitted', 'cancellation_submitted'], DB::table('customer_notifications')->pluck('message')->all());
    }

    public function test_verified_guest_gets_the_submission_and_the_send_back_instruction_on_whatsapp(): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();
        $refund = $this->completedRefund($this->paidOrder(verifiedPhone: true));
        $service = app(RefundService::class);
        $cs = $this->staff('customer-service');

        $service->recordEvidence($refund, 'insufficient', 'whatsapp', 'Resi tidak terlihat', $cs);
        $service->recordEvidence($refund, 'received', 'whatsapp', 'Video lengkap', $cs);
        $service->approve($refund, $refund->requested_amount, null, $this->staff('owner'));
        app(RefundReturnService::class)->receive($refund, 'good', null, $cs);
        $service->markRefunded($refund, 'TRF-001', null, $cs);

        Mail::assertNothingQueued();
        Queue::assertPushed(SendCustomerWhatsApp::class, 2);
        $this->assertSame(['refund_submitted', 'refund_send_back'], DB::table('customer_notifications')->pluck('message')->all());
    }

    public function test_member_still_gets_every_message_by_email(): void
    {
        Mail::fake();
        $service = app(CancellationService::class);
        $admin = $this->staff('store-admin');
        $approved = $service->approveByStore($this->validatedRequest($this->paidOrder()), $admin);
        $service->markRefunded($approved, $admin);

        $this->assertSame(['cancellation_submitted', 'cancellation_refund_pending', 'cancellation_refunded'], $this->queuedKeys());
    }

    public function test_cs_marks_a_guest_as_informed_manually_and_it_is_audited(): void
    {
        $refund = $this->completedRefund($this->paidOrder(verifiedPhone: true));
        $cs = $this->staff('customer-service');
        $url = "/api/v1/admin/refunds/{$refund->public_ref}";

        $this->actingAs($cs)->postJson("{$url}/customer-informed", ['template' => 'Dana refund sudah ditransfer'])->assertCreated()
            ->assertJsonPath('data.informed.0.template', 'Dana refund sudah ditransfer')->assertJsonPath('data.informed.0.by', $cs->name);

        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.informed_manually', 'actor_user_id' => $cs->id, 'auditable_id' => $refund->id]);
        $this->actingAs($cs)->getJson("{$url}/reply-templates")->assertOk()->assertJsonPath('data.informed.0.template', 'Dana refund sudah ditransfer');
        $this->actingAs($cs)->postJson("{$url}/customer-informed", ['template' => 'a
b'])->assertStatus(422);
        $this->actingAs($cs)->postJson("{$url}/customer-informed", [])->assertStatus(422);
        $this->actingAs($this->staff('warehouse'))->postJson("{$url}/customer-informed", ['template' => 'x'])->assertForbidden();
    }

    public function test_the_manual_guest_templates_are_seeded_once_and_never_overwrite_edits(): void
    {
        $title = 'Refund ditolak';
        ReplyTemplate::where('title', $title)->update(['body' => 'Disunting CS']);
        $count = ReplyTemplate::count();

        $this->seed(ReplyTemplateSeeder::class);

        $this->assertSame($count, ReplyTemplate::count());
        $this->assertSame('Disunting CS', ReplyTemplate::where('title', $title)->value('body'));
        $this->assertSame(27, $count); // 10 awal dan tamu, 7 Retur & Tukar (D-251), 10 Chat website (D-283)
    }

    // ---- Pesanan menunggu persetujuan (D-132) disetujui atau ditolak Admin Toko (D-159) ----

    private function awaiting(Order $order): Order
    {
        $order->forceFill(['status' => Order::AWAITING_APPROVAL, 'review_due_at' => now()->addDay()])->save();

        return $order->fresh();
    }

    public function test_member_gets_one_approval_email_with_the_payment_deadline(): void
    {
        Mail::fake();
        Http::fake();
        $this->whatsappReady();
        $order = $this->awaiting($this->memberOrder());
        $review = app(OrderReviewService::class);

        $approved = $review->approve($order, $this->staff('store-admin'), 'Catatan internal staf');
        app(CustomerNotifier::class)->orderApproved($approved->fresh());

        $deadline = $approved->fresh()->expires_at->setTimezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB';
        Http::assertNothingSent();
        $this->assertSame(['order_approved'], $this->queuedKeys());
        Mail::assertQueued(CustomerOrderUpdate::class, fn (CustomerOrderUpdate $mail) => $mail->hasTo('member@example.com') && $mail->reference === $deadline);
        $html = Mail::queued(CustomerOrderUpdate::class)->first()->render();
        $this->assertStringContainsString($deadline, $html);
        $this->assertStringContainsString('Batas bayar', $html);
        $this->assertStringNotContainsString('Catatan internal', $html);
    }

    public function test_verified_guest_gets_the_approval_on_whatsapp_only(): void
    {
        Mail::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $this->whatsappReady();
        $order = $this->awaiting($this->order(verifiedPhone: true));

        app(OrderReviewService::class)->approve($order, $this->staff('store-admin'), null);

        Mail::assertNothingQueued();
        Http::assertSentCount(1);
        Http::assertSent(fn ($sent) => $sent['template']['name'] === 'order_update' && $sent['to'] === '6281234567890'
            && str_contains($sent['template']['components'][0]['parameters'][1]['text'], 'sudah disetujui dan bisa dibayar sebelum'));
        $this->assertSame(['whatsapp'], DB::table('customer_notifications')->pluck('channel')->all());
    }

    public function test_guest_without_a_verified_number_gets_the_approval_on_whatsapp(): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();
        $order = $this->awaiting($this->order());

        app(OrderReviewService::class)->approve($order, $this->staff('store-admin'), null);

        Mail::assertNothingQueued();
        $this->assertSame(['whatsapp'], DB::table('customer_notifications')->pluck('channel')->all());
    }

    public function test_rejection_of_an_awaiting_order_sends_nothing(): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();
        $admin = $this->staff('store-admin');

        app(OrderReviewService::class)->reject($this->awaiting($this->memberOrder()), $admin, 'Nomor mencurigakan');
        app(OrderReviewService::class)->reject($this->awaiting($this->order(verifiedPhone: true)), $admin, 'Nomor mencurigakan');

        Mail::assertNothingQueued();
        Queue::assertNotPushed(SendCustomerWhatsApp::class);
        $this->assertSame(0, DB::table('customer_notifications')->count());
    }

    public function test_a_failed_approval_send_does_not_undo_the_approval(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('550 rejected member@example.com'));
        $order = $this->awaiting($this->memberOrder());

        app(OrderReviewService::class)->approve($order, $this->staff('store-admin'), null);

        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame('failed', DB::table('customer_notifications')->where('order_id', $order->id)->value('status'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'Customer notification failed'
            && ! str_contains(json_encode($context), 'member@example.com'));
    }

    #[DataProvider('connectionMatrix')]
    public function test_approval_message_follows_the_connection_master(string $mode, string $buyer, bool $template, ?string $expected): void
    {
        Mail::fake();
        Queue::fake();
        $this->whatsappReady();

        if (! $template) {
            Setting::where('key', 'notifications.customer_whatsapp_template')->update(['value' => null]);
        }

        Setting::updateOrCreate(['key' => ConnectionChannels::KEY], ['value' => $mode, 'type' => 'string', 'group' => 'connection', 'is_public' => false]);
        $order = $this->awaiting($buyer === 'member' ? $this->memberOrder() : $this->order(verifiedPhone: $buyer === 'verified_guest'));

        app(OrderReviewService::class)->approve($order, $this->staff('store-admin'), null);

        $this->assertSame(Order::PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame($expected ? [$expected] : [], DB::table('customer_notifications')->pluck('channel')->all());
        $expected === 'mail' ? Mail::assertQueuedCount(1) : Mail::assertNothingQueued();
        $expected === 'whatsapp' ? Queue::assertPushed(SendCustomerWhatsApp::class, 1) : Queue::assertNotPushed(SendCustomerWhatsApp::class);
    }

    /** D-264: pesanan Selesai mengirim tautan penilaian ke tamu; tautannya membuka form tanpa data pribadi. */
    public function test_delivered_guest_order_gets_a_signed_review_link(): void
    {
        Mail::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $this->whatsappReady();
        Setting::where('key', 'notifications.customer_whatsapp_delivered_template')->update(['value' => 'order_delivered']);
        $order = $this->paidGuestOrder();
        $admin = $this->staff('store-admin');
        app(OrderStatusService::class)->arrange($order, $admin, 'manual', 'MAN-003');
        app(OrderStatusService::class)->markShipped($order->fresh(), $admin);
        app(OrderStatusService::class)->complete($order->fresh(), $admin);

        $link = '';
        Http::assertSent(function ($sent) use (&$link) {
            if ($sent['template']['name'] !== 'order_delivered') {
                return false;
            }
            $link = $sent['template']['components'][0]['parameters'][1]['text'];

            return true;
        });
        $this->flushSession();
        auth()->logout();
        $review = ['sku' => 'NAS-01', 'rating' => 4];

        // Tanpa tautan sah: tidak bisa menilai.
        $this->postJson("/api/v1/orders/{$order->public_ref}/reviews", $review)->assertNotFound();
        $this->get(str_replace('signature=', 'signature=x', $link))->assertRedirect('/cek-pesanan');
        $this->get("/nilai/{$order->public_ref}")->assertRedirect('/cek-pesanan');

        $this->get($link)->assertOk()->assertSee($order->order_number)->assertSee('NAS-01')
            ->assertDontSee('Budi')->assertDontSee('Jl. Rahasia')->assertDontSee('81234567890')->assertDontSee('budi@example.com');
        $this->postJson("/api/v1/orders/{$order->public_ref}/reviews", $review)->assertCreated();
        // Akses dari tautan hanya untuk menilai, bukan untuk membuka data pesanan.
        $this->getJson("/api/v1/orders/{$order->public_ref}")->assertNotFound();
        $this->travel(31)->days();
        $this->get($link)->assertRedirect('/cek-pesanan');
    }

    public function test_delivered_message_falls_back_to_email_for_guests_and_is_always_email_for_members(): void
    {
        Mail::fake();
        Http::fake();
        $guest = $this->order();
        app(CustomerNotifier::class)->delivered($guest);
        $this->whatsappReady();
        Setting::where('key', 'notifications.customer_whatsapp_delivered_template')->update(['value' => 'order_delivered']);
        $member = $this->memberOrder();
        app(CustomerNotifier::class)->delivered($member);
        app(CustomerNotifier::class)->delivered($member);

        Http::assertNothingSent();
        $this->assertSame(['order_delivered', 'order_delivered_member'], $this->queuedKeys());
        [$toGuest, $toMember] = Mail::queued(CustomerOrderUpdate::class)->all();
        $this->assertStringContainsString("/nilai/{$guest->public_ref}?", $toGuest->render());
        $this->assertStringContainsString('/akun/penilaian', $toMember->render());
        $this->assertStringNotContainsString('/nilai/', $toMember->render());
    }

    // ---- Pembayaran diterima (D-271): hanya tamu ----

    public function test_guest_payment_sends_one_whatsapp_with_the_paid_template(): void
    {
        Mail::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $this->whatsappReady();
        Setting::where('key', 'notifications.customer_whatsapp_paid_template')->update(['value' => 'order_paid']);
        $order = $this->order();
        Http::assertNothingSent();

        app(OrderStatusService::class)->markPaid($order);
        app(OrderStatusService::class)->markPaid($order->fresh());
        app(CustomerNotifier::class)->paid($order->fresh());

        Mail::assertNothingQueued();
        Http::assertSentCount(1);
        Http::assertSent(fn ($sent) => $sent['template']['name'] === 'order_paid'
            && array_slice($values = array_column($sent['template']['components'][0]['parameters'], 'text'), 0, 2) === [$order->order_number, 'Rp'.number_format($order->total, 0, ',', '.')]
            && str_contains($values[2], "/pesanan/{$order->public_ref}/buka?"));
    }

    public function test_guest_payment_falls_back_to_email_and_members_get_nothing(): void
    {
        Mail::fake();
        Http::fake();
        $this->whatsappReady(); // template lain siap, template pembayaran masih kosong
        app(OrderStatusService::class)->markPaid($this->order());
        app(OrderStatusService::class)->markPaid($this->memberOrder());

        Http::assertNothingSent();
        $this->assertSame(['order_paid'], $this->queuedKeys());
    }

    public function test_a_failed_payment_message_does_not_undo_the_payment(): void
    {
        $order = $this->order();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('550 rejected'));

        app(OrderStatusService::class)->markPaid($order);

        $this->assertSame(Order::PAID, $order->fresh()->status);
        $this->assertSame('failed', DB::table('customer_notifications')->value('status'));
    }

    // ---- Tautan pesan langsung ke status pesanan (D-272) ----

    public function test_message_link_opens_the_status_without_personal_data_or_actions(): void
    {
        $order = $this->paidGuestOrder();
        $this->shipManually($order, 'MAN-020');
        $url = $order->statusUrl('id');
        $this->flushSession();
        auth()->logout();
        $api = "/api/v1/orders/{$order->public_ref}";

        $this->getJson($api)->assertNotFound();
        $this->get(str_replace('signature=', 'signature=x', $url))->assertRedirect('/cek-pesanan');
        $this->get("/pesanan/{$order->public_ref}/buka")->assertRedirect('/cek-pesanan');
        $this->getJson($api)->assertNotFound();

        $this->get($url)->assertRedirect("/pesanan/{$order->public_ref}?lang=id");
        $response = $this->getJson($api)->assertOk()->assertJsonPath('data.status', Order::SHIPPED)->assertJsonPath('data.limited', true)
            ->assertJsonPath('data.shipment.waybill_id', 'MAN-020')->assertJsonPath('data.customer_name', 'Budi')->assertJsonPath('data.shipping_address.city', 'Malang');
        foreach (['Budi Uji', 'Jl. Rahasia', '81234567890', 'budi@example.com', 'Klojen', '65111'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
        $this->getJson("{$api}/tracking")->assertOk()->assertJsonPath('data.driver', null);

        // Hanya melihat: tindakan dan berkas pribadi tetap tertutup.
        foreach (['cancel', 'cancellation', 'payment', 'payment/sync', 'payment/reset', 'reviews'] as $action) {
            $this->postJson("{$api}/{$action}")->assertNotFound();
        }
        $this->getJson("{$api}/delivery-proofs/0")->assertNotFound();

        // Cek Pesanan dengan kontak yang cocok tetap membuka data lengkap.
        $this->postJson('/api/v1/orders/lookup', ['order_number' => $order->order_number, 'contact' => '081234567890'])->assertOk();
        $this->getJson($api)->assertOk()->assertJsonMissingPath('data.limited')->assertJsonPath('data.customer_email', 'budi@example.com');

        $this->flushSession();
        $this->travel(31)->days();
        $this->get($url)->assertRedirect('/cek-pesanan');
    }

    public function test_message_link_of_an_unpaid_order_asks_for_the_contact_first_except_for_its_member(): void
    {
        $guest = $this->order();
        $this->flushSession();
        $this->get($guest->statusUrl('en'))->assertRedirect($guest->lookupUrl('en'));
        $this->getJson("/api/v1/orders/{$guest->public_ref}")->assertNotFound();

        $member = $this->memberOrder(); // masih masuk sebagai pemiliknya
        $this->get($member->statusUrl('id'))->assertRedirect("/pesanan/{$member->public_ref}?lang=id");
        $this->getJson("/api/v1/orders/{$member->public_ref}")->assertOk()->assertJsonMissingPath('data.limited');
    }

    public function test_email_buttons_open_the_status_directly_except_where_full_access_is_needed(): void
    {
        $order = $this->paidGuestOrder();
        $button = fn (string $message) => html_entity_decode((new CustomerOrderUpdate($message, $order->order_number, 'X'))->locale('id')->render());

        foreach (['order_paid', 'order_shipped', 'cancellation_submitted', 'refund_submitted'] as $message) {
            $this->assertStringContainsString("/pesanan/{$order->public_ref}/buka?", $button($message), $message);
        }
        foreach (['review_reminder', 'refund_return_label'] as $message) {
            $this->assertStringContainsString('/cek-pesanan?lang=id&no='.$order->order_number, $button($message), $message);
        }
    }
}
