<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\StaffEvent;
use App\Services\Otp\OtpSender;
use App\Services\PhoneOtpService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

/**
 * Verifikasi wajib di checkout: member lewat akun terverifikasi, tamu lewat OTP WhatsApp saja (D-160, tanpa cadangan email).
 */
class CheckoutVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+6281234567890';

    private const EMAIL = 'budi@example.com';

    public bool $failing = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.otp_required' => true]);

        $this->app->instance(OtpSender::class, new class($this) implements OtpSender
        {
            public function __construct(private CheckoutVerificationTest $test) {}

            public function send(string $phone, string $code): void
            {
                if ($this->test->failing) {
                    throw new RuntimeException('meta down', 500);
                }
            }
        });

        $warehouse = Warehouse::where('code', 'MLG')->firstOrFail();
        $variant = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true])
            ->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => 20]);
    }

    private function addToCart(): void
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 1])->assertOk();
    }

    private function checkout(array $overrides = [], string $key = 'key-0000000000000001')
    {
        return $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji',
            'customer_email' => self::EMAIL,
            'customer_phone' => '0812-3456-7890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt',
            'service' => 'ez',
            ...$overrides,
        ]);
    }

    private function member(bool $phoneVerified = true): User
    {
        $user = User::factory()->create(['name' => 'Akun Asli', 'email' => 'akun@example.com']);
        $user->forceFill(['phone' => '+6281299998888', 'phone_verified_at' => $phoneVerified ? now() : null])->save();

        return $user;
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    public function test_member_without_verified_whatsapp_is_sent_to_the_account_page(): void
    {
        $this->actingAs($this->member(phoneVerified: false));
        $this->addToCart();

        $this->checkout()->assertUnprocessable()->assertJsonPath('errors.account.0', 'account_incomplete');
        $this->get('/checkout')->assertRedirect('/akun');
        $this->assertSame(0, Order::count());
    }

    public function test_complete_member_checks_out_without_contact_fields_or_otp_and_the_account_wins(): void
    {
        $member = $this->member();
        $this->actingAs($member);
        $this->addToCart();
        $this->get('/checkout')->assertOk();

        // Isian browser untuk nama, email, dan nomor tidak dipercaya: yang tersimpan selalu data akun.
        $this->checkout([
            'customer_name' => 'Penipu', 'customer_email' => 'lain@example.com', 'customer_phone' => '0811-0000-0000',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111', 'recipient_name' => 'Ibu Penerima', 'phone' => '0813-1111-2222'],
        ])->assertCreated();

        $order = Order::sole();
        $this->assertSame([$member->id, 'Akun Asli', 'akun@example.com', '+6281299998888', PhoneOtpService::VIA_ACCOUNT], [$order->user_id, $order->customer_name, $order->customer_email, $order->customer_phone, $order->customer_verification]);
        $this->assertNotNull($order->customer_phone_verified_at);
        // Label kurir boleh untuk penerima lain; tidak dipakai untuk pesan otomatis.
        $this->assertSame(['Ibu Penerima', '+6281311112222'], [$order->shipping_address['recipient'], $order->shipping_address['phone']]);
    }

    public function test_member_checkout_needs_no_contact_fields_at_all(): void
    {
        $this->actingAs($this->member());
        $this->addToCart();

        $this->withHeader('Idempotency-Key', 'key-0000000000000009')->postJson('/api/v1/checkout', [
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt', 'service' => 'ez',
        ])->assertCreated();

        $this->assertSame(['Akun Asli', '+6281299998888'], [Order::sole()->shipping_address['recipient'], Order::sole()->shipping_address['phone']]);
    }

    public function test_guest_without_otp_is_rejected_and_with_otp_is_marked_whatsapp(): void
    {
        $this->addToCart();
        $this->checkout()->assertUnprocessable()->assertJsonPath('errors.customer_phone.0', 'phone_unverified');

        $this->withCredentials()->withCookie(PhoneOtpService::DEVICE_COOKIE, app(PhoneOtpService::class)->deviceCookie(self::PHONE)->getValue());
        $this->checkout([], 'key-0000000000000002')->assertCreated();

        $order = Order::sole();
        $this->assertNull($order->user_id);
        $this->assertSame(PhoneOtpService::VIA_WHATSAPP, $order->customer_verification);
        $this->assertNotNull($order->customer_phone_verified_at);
    }

    public function test_guest_is_blocked_when_whatsapp_fails_and_customer_service_is_told(): void
    {
        Notification::fake();
        $cs = $this->staff('customer-service');
        $this->failing = true;
        $this->addToCart();

        $this->postJson('/api/v1/phone-otp/send', ['phone' => self::PHONE])->assertStatus(503)->assertJsonPath('errors.phone.0', 'otp_unavailable');
        $this->postJson('/api/v1/phone-otp/send', ['phone' => self::PHONE])->assertStatus(503);
        Notification::assertSentToTimes($cs, StaffEvent::class, 1);

        $this->checkout()->assertUnprocessable()->assertJsonPath('errors.customer_phone.0', 'phone_unverified');
    }

    public function test_the_email_code_fallback_no_longer_exists(): void
    {
        foreach (['send', 'verify'] as $step) {
            $status = $this->postJson("/api/v1/phone-otp/email/{$step}", ['phone' => self::PHONE, 'email' => self::EMAIL, 'code' => '123456'])->status();
            $this->assertContains($status, [404, 405], "phone-otp/email/{$step} masih ada");
        }
        $this->assertDatabaseMissing('settings', ['key' => 'checkout.email_fallback_enabled']);
    }

    public function test_repeated_member_submission_with_the_same_key_creates_one_order(): void
    {
        $this->actingAs($this->member());
        $this->addToCart();

        $this->checkout()->assertCreated();
        $this->checkout()->assertOk();

        $this->assertSame(1, Order::count());
    }

    public function test_guest_checkout_without_the_otp_switch_keeps_working_without_markers(): void
    {
        config(['services.whatsapp.otp_required' => false]);
        $this->addToCart();

        $this->checkout()->assertCreated();

        $order = Order::sole();
        $this->assertNull($order->customer_verification);
        $this->assertNull($order->customer_phone_verified_at);
    }
}
