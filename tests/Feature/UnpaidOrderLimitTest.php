<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Models\Voucher;
use App\Models\Warehouse;
use App\Services\CheckoutService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** D-161: batas jumlah pesanan belum dibayar sekaligus per tamu (nomor WhatsApp) dan per member (akun). */
class UnpaidOrderLimitTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        // Batas harian per nomor (bawaan 5) tidak boleh mendahului batas yang diuji di sini.
        Setting::where('key', 'antifraud.max_orders_per_day')->update(['value' => '50']);
        $product = Product::create(['name' => 'Produk Uji', 'slug' => 'produk-uji', 'is_published' => true]);
        $this->variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->firstOrFail()->id, 'product_variant_id' => $this->variant->id, 'quantity' => 100]);
    }

    private function checkout(string $phone = '0812-3456-7890', array $overrides = [], ?string $key = null)
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 1])->assertOk();

        return $this->withHeader('Idempotency-Key', $key ?? sprintf('key-%016d', ++$this->keys))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji',
            'customer_email' => 'budi@example.com',
            'customer_phone' => $phone,
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt',
            'service' => 'ez',
            ...$overrides,
        ]);
    }

    private function assertLimitReached($response): void
    {
        $response->assertUnprocessable()->assertJsonPath('errors.orders.0', 'unpaid_limit_reached');
    }

    private function member(string $phone = '+6281277776666'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['phone' => $phone, 'phone_verified_at' => now()])->save();

        return $user;
    }

    private function reserved(): int
    {
        return (int) InventoryStock::where('product_variant_id', $this->variant->id)->value('reserved');
    }

    public function test_guest_third_order_passes_and_fourth_is_rejected_without_holding_anything(): void
    {
        $voucher = Voucher::create(['code' => 'HEMAT5', 'type' => 'fixed', 'value' => 5000, 'min_subtotal' => 0, 'is_active' => true, 'per_customer_limit' => 1]);

        foreach (range(1, 3) as $_) {
            $this->checkout()->assertCreated();
        }

        $this->assertLimitReached($this->checkout(overrides: ['voucher_codes' => ['HEMAT5']]));

        // Tidak ada pesanan setengah jadi, stok tambahan, atau pemakaian voucher; item tetap di keranjang.
        $this->assertSame(3, Order::count());
        $this->assertSame(3, $this->reserved());
        $this->assertSame(0, (int) $voucher->fresh()->used_count);
        $this->assertDatabaseCount('voucher_redemptions', 0);
        $this->assertNotEmpty($this->getJson('/api/v1/cart')->json('data.items'));

        // Nomor lain tidak terpengaruh.
        $this->checkout('0812-9999-0000')->assertCreated();
    }

    public function test_cancelled_expired_and_paid_orders_free_a_slot(): void
    {
        foreach (range(1, 3) as $_) {
            $this->checkout()->assertCreated();
        }

        [$first, $second, $third] = Order::orderBy('id')->get()->all();

        $first->forceFill(['status' => Order::CANCELLED])->save();
        $this->checkout()->assertCreated();
        $this->assertLimitReached($this->checkout());

        // Menunggu bayar yang sudah lewat batas tidak dihitung, walau orders:expire belum berjalan.
        $second->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->checkout()->assertCreated();
        $this->assertLimitReached($this->checkout());

        $third->forceFill(['status' => Order::PAID, 'payment_status' => 'paid'])->save();
        $this->checkout()->assertCreated();
        $this->assertLimitReached($this->checkout());
    }

    public function test_awaiting_approval_counts_toward_the_limit(): void
    {
        // Pesanan tamu menunggu persetujuan sudah menolak checkout baru lewat approval_pending (D-132 butir 3), jadi diuji pada member
        // yang mengganti nomor akunnya: pemeriksaan per nomor tidak berlaku, hitungan per akun tetap.
        $member = $this->member();
        $this->actingAs($member);

        foreach (range(1, 3) as $_) {
            $this->checkout()->assertCreated();
        }

        Order::orderBy('id')->firstOrFail()->forceFill(['status' => Order::AWAITING_APPROVAL])->save();
        $member->forceFill(['phone' => '+6281288889999'])->save();

        $this->assertLimitReached($this->checkout());
    }

    public function test_member_limit_follows_the_account_even_with_another_number(): void
    {
        $member = $this->member();
        $this->actingAs($member);

        foreach (range(1, 3) as $_) {
            $this->checkout()->assertCreated();
        }

        $member->forceFill(['phone' => '+6281288889999'])->save();
        $this->assertLimitReached($this->checkout());
        $this->assertSame(3, Order::where('user_id', $member->id)->count());
    }

    public function test_member_and_guest_orders_do_not_count_toward_each_other(): void
    {
        // Pesanan tamu lama dengan nomor yang kini milik akun (OTP mati di tes) tidak memakan jatah member, dan sebaliknya.
        foreach (range(1, 3) as $_) {
            $this->checkout('0812-7777-6666')->assertCreated();
        }

        $this->actingAs($this->member('+6281277776666'));

        foreach (range(1, 3) as $_) {
            $this->checkout()->assertCreated();
        }

        $this->assertLimitReached($this->checkout());
        $this->assertSame(3, Order::whereNull('user_id')->count());
        $this->assertSame(3, Order::whereNotNull('user_id')->count());
    }

    public function test_same_idempotency_key_returns_the_same_order_instead_of_the_limit_error(): void
    {
        $this->checkout()->assertCreated();
        $this->checkout()->assertCreated();
        $ref = $this->checkout(key: 'key-third-order-0001')->assertCreated()->json('data.public_ref');

        $this->checkout(key: 'key-third-order-0001')->assertOk()->assertJsonPath('data.public_ref', $ref)->assertJsonPath('data.token', null);
        $this->assertSame(3, Order::count());
    }

    public function test_limit_follows_the_setting(): void
    {
        Setting::where('key', 'checkout.max_unpaid_orders')->update(['value' => '1']);

        $this->checkout()->assertCreated();
        $this->assertLimitReached($this->checkout());
    }

    /** @return array<string, array{string|null}> */
    public static function invalidStoredValues(): array
    {
        return ['nol' => ['0'], 'kosong' => [''], 'null' => [null], 'huruf' => ['abc'], 'negatif' => ['-2'], 'di atas 10' => ['50'], 'pecahan' => ['2.5']];
    }

    #[DataProvider('invalidStoredValues')]
    public function test_invalid_or_empty_stored_value_falls_back_to_three(?string $value): void
    {
        Setting::where('key', 'checkout.max_unpaid_orders')->update(['value' => $value]);

        $this->assertSame(3, CheckoutService::maxUnpaidOrders());
    }

    public function test_missing_setting_row_falls_back_to_three(): void
    {
        Setting::where('key', 'checkout.max_unpaid_orders')->delete();

        $this->assertSame(3, CheckoutService::maxUnpaidOrders());
    }

    public function test_only_super_admin_changes_the_limit_and_the_change_is_audited(): void
    {
        $key = 'checkout.max_unpaid_orders';

        foreach (['store-admin', 'owner', 'marketing', 'customer-service', 'warehouse'] as $role) {
            $staff = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
            $staff->assignRole($role);
            $this->actingAs($staff)->patchJson("/api/v1/admin/settings/{$key}", ['value' => 5])->assertForbidden();
        }

        $super = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $super->assignRole('super-admin');
        $this->actingAs($super);

        foreach ([0, 11, 'abc', ''] as $bad) {
            $this->patchJson("/api/v1/admin/settings/{$key}", ['value' => $bad])->assertUnprocessable();
        }

        $this->patchJson("/api/v1/admin/settings/{$key}", ['value' => 5])->assertOk();
        $this->assertSame('5', Setting::where('key', $key)->value('value'));
        $this->assertSame(['key' => $key, 'old' => '3', 'new' => '5'], AuditLog::where('action', 'setting.updated')->latest('id')->firstOrFail()->changes);
        $this->assertContains($key, collect($this->getJson('/api/v1/admin/settings')->json('data.settings'))->pluck('key')->all());
    }

    public function test_checkout_page_has_the_limit_message_in_both_languages(): void
    {
        $texts = ['id' => ['Anda sudah punya beberapa pesanan yang belum dibayar', 'Cek pesanan Anda'], 'en' => ['You already have several unpaid orders', 'Check your order']];
        foreach ($texts as $locale => [$message, $link]) {
            $this->withUnencryptedCookie('tuffero_locale', $locale)->get('/checkout')->assertOk()
                ->assertSee('id="co-unpaid"', false)->assertSee($message)->assertSee($link)->assertSee('href="/cek-pesanan"', false);
        }
    }
}
