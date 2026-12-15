<?php

namespace Tests\Feature;

use App\Models\AppDevice;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\PrivacyRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Voucher;
use App\Models\Warehouse;
use App\Notifications\PrivacyRequestUpdate;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** D-186: persetujuan dua orang dan permintaan data pribadi (UU PDP). */
class ApprovalAndPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $this->variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        $this->warehouse = Warehouse::where('code', 'MLG')->firstOrFail();
        InventoryStock::create(['warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->variant->id, 'quantity' => 100]);
    }

    private function staff(?string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now(), 'is_active' => true]);
        $user->forceFill(['mfa_required' => false])->save();
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function decide(User $actor, string $id, bool $approve, ?string $note = null)
    {
        return $this->actingAs($actor)->postJson("/api/v1/admin/approvals/{$id}/decide", ['approve' => $approve, 'note' => $note]);
    }

    public function test_big_price_drop_waits_for_owner_and_small_drop_goes_through(): void
    {
        $admin = $this->staff('store-admin');
        $url = "/api/v1/admin/variants/{$this->variant->public_id}";
        $base = ['sku' => 'NAS-01', 'name' => 'Standar', 'weight_gram' => 500, 'is_active' => true];

        $this->actingAs($admin)->patchJson($url, [...$base, 'price' => 45000])->assertOk();
        $this->assertSame(45000, $this->variant->fresh()->price);

        $this->actingAs($admin)->patchJson($url, [...$base, 'price' => 20000])->assertStatus(202)->assertJsonPath('data.approval_pending', true);
        $this->assertSame(45000, $this->variant->fresh()->price);
        $approval = ApprovalRequest::sole();

        $this->decide($admin, $approval->public_id, true)->assertForbidden();
        $this->decide($this->staff('owner'), $approval->public_id, true)->assertOk();
        $this->assertSame(20000, $this->variant->fresh()->price);
        $this->assertSame(ApprovalRequest::APPROVED, $approval->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'variant.updated')->where('actor_user_id', $admin->id)->exists());
        $this->assertSame(1, $admin->notifications()->count());
    }

    public function test_large_stock_change_is_held_rejection_needs_a_note_and_stale_approval_fails(): void
    {
        $admin = $this->staff('store-admin');
        $owner = $this->staff('owner');
        $body = ['warehouse_id' => $this->warehouse->public_id, 'product_variant_id' => $this->variant->public_id, 'type' => 'adjustment', 'note' => 'hitung ulang'];

        $this->actingAs($admin)->postJson('/api/v1/admin/stock/adjust', [...$body, 'quantity_change' => -10])->assertOk();
        $this->actingAs($admin)->postJson('/api/v1/admin/stock/adjust', [...$body, 'quantity_change' => -80])->assertStatus(202);
        $this->assertSame(90, InventoryStock::sole()->quantity);

        $first = ApprovalRequest::sole();
        $this->decide($owner, $first->public_id, false)->assertJsonValidationErrors('note');
        $this->decide($owner, $first->public_id, false, 'salah hitung')->assertOk();
        $this->assertSame(ApprovalRequest::REJECTED, $first->fresh()->status);

        // Disetujui setelah stok berubah: perubahan tidak bisa dijalankan dan ditandai gagal, stok tidak minus.
        $this->actingAs($admin)->postJson('/api/v1/admin/stock/adjust', [...$body, 'quantity_change' => -80])->assertStatus(202);
        InventoryStock::query()->update(['quantity' => 30]);
        $second = ApprovalRequest::where('status', 'pending')->sole();
        $this->decide($owner, $second->public_id, true)->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertSame(30, InventoryStock::sole()->quantity);
    }

    public function test_requester_cannot_approve_own_voucher_and_expired_requests_cannot_be_decided(): void
    {
        $super = $this->staff('super-admin');
        $voucher = ['code' => 'BESAR60', 'type' => 'percent', 'value' => 60, 'min_subtotal' => 0, 'is_active' => true, 'per_customer_limit' => 1];

        $this->actingAs($super)->postJson('/api/v1/admin/vouchers', $voucher)->assertStatus(202);
        $approval = ApprovalRequest::sole();
        $this->decide($super, $approval->public_id, true)->assertJsonValidationErrors('approval');
        $this->decide($this->staff('owner'), $approval->public_id, true)->assertOk();
        $this->assertTrue(Voucher::where('code', 'BESAR60')->exists());

        $this->actingAs($super)->postJson('/api/v1/admin/vouchers', [...$voucher, 'code' => 'KECIL10', 'value' => 10])->assertCreated();

        $this->actingAs($super)->postJson('/api/v1/admin/vouchers', [...$voucher, 'code' => 'LAMA70', 'value' => 70])->assertStatus(202);
        $this->travel(73)->hours();
        // Sesi lama melewati batas tidak aktif (D-205); pengguna nyata masuk lagi, jadi mulai sesi baru.
        $this->flushSession();
        $this->decide($this->staff('owner'), ApprovalRequest::where('summary', 'like', '%LAMA70%')->value('public_id'), true)->assertJsonValidationErrors('approval');
        $this->assertFalse(Voucher::where('code', 'LAMA70')->exists());
    }

    public function test_new_owner_account_waits_and_password_is_never_stored_plain(): void
    {
        $super = $this->staff('super-admin');
        $this->actingAs($super)->postJson('/api/v1/admin/users', ['name' => 'Pemilik Baru', 'email' => 'pemilik@tuffero.test', 'role' => 'owner', 'password' => 'Sandi-Kuat-Sekali-981'])->assertStatus(202);

        $approval = ApprovalRequest::sole();
        $this->assertStringNotContainsString('Sandi-Kuat-Sekali-981', json_encode($approval->payload));
        $this->assertFalse(User::where('email', 'pemilik@tuffero.test')->exists());

        $this->decide($this->staff('super-admin'), $approval->public_id, true)->assertOk();
        $owner = User::where('email', 'pemilik@tuffero.test')->firstOrFail();
        $this->assertTrue($owner->hasRole('owner'));
        $this->assertTrue(Hash::check('Sandi-Kuat-Sekali-981', $owner->password));
    }

    public function test_customer_requests_a_data_copy_and_only_they_can_download_it(): void
    {
        Notification::fake();
        Storage::fake('local');
        $customer = $this->staff(null);

        $this->actingAs($customer)->get('/akun')->assertOk()->assertSee('Data pribadi')->assertSee('Minta salinan data');
        $this->actingAs($customer)->postJson('/api/v1/account/privacy-requests', ['type' => 'export'])->assertCreated();
        $this->actingAs($customer)->postJson('/api/v1/account/privacy-requests', ['type' => 'export'])->assertJsonValidationErrors('type');
        $this->actingAs($this->staff('store-admin'))->postJson('/api/v1/account/privacy-requests', ['type' => 'export'])->assertJsonValidationErrors('type');

        $request = PrivacyRequest::sole();
        $this->actingAs($this->staff('owner'))->postJson("/api/v1/admin/privacy-requests/{$request->public_id}/process")->assertForbidden();
        $this->actingAs($this->staff('super-admin'))->postJson("/api/v1/admin/privacy-requests/{$request->public_id}/process")->assertOk();

        $download = $this->actingAs($customer)->get("/api/v1/account/privacy-requests/{$request->public_id}/download")->assertOk();
        $this->assertStringContainsString($customer->email, $download->streamedContent());
        $this->actingAs($this->staff(null))->get("/api/v1/account/privacy-requests/{$request->public_id}/download")->assertNotFound();
        Notification::assertSentOnDemand(PrivacyRequestUpdate::class);
    }

    public function test_erase_waits_for_active_orders_then_deletes_account_and_masks_orders(): void
    {
        Notification::fake();
        $customer = $this->staff(null);
        $order = Order::create([
            'user_id' => $customer->id, 'public_ref' => (string) str()->uuid(), 'order_number' => 'TF-UJI-1', 'access_token_hash' => str_repeat('a', 64),
            'idempotency_key' => 'kunci-uji-privasi-1', 'warehouse_id' => $this->warehouse->id, 'customer_name' => 'Budi Rahasia', 'customer_email' => 'budi@example.com',
            'customer_phone' => '+6281234567890', 'shipping_address' => ['street' => 'Jl. Rahasia 1', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'ip_address' => '203.0.113.5', 'shipping_courier' => 'jnt', 'shipping_service' => 'ez', 'status' => Order::PENDING_PAYMENT, 'payment_status' => 'pending',
            'shipping_status' => 'pending', 'subtotal' => 50000, 'discount_total' => 0, 'shipping_fee' => 10000, 'total' => 60000, 'expires_at' => now()->addHour(),
        ]);

        // CS mencatat atas nama pelanggan.
        $this->actingAs($this->staff('customer-service'))->postJson("/api/v1/admin/customers/{$customer->public_id}/privacy-requests", ['type' => 'erase', 'note' => 'chat dari nomor akun'])->assertCreated();
        $request = PrivacyRequest::sole();
        $this->assertSame('cs', $request->channel);

        $super = $this->staff('super-admin');
        $this->actingAs($super)->postJson("/api/v1/admin/privacy-requests/{$request->public_id}/process")->assertJsonValidationErrors('request');
        $this->assertNotNull($customer->fresh());

        $order->update(['status' => Order::COMPLETED]);
        $this->actingAs($super)->postJson("/api/v1/admin/privacy-requests/{$request->public_id}/process")->assertOk();

        $this->assertNull(User::find($customer->id));
        $order->refresh();
        $this->assertSame(['Pelanggan terhapus', '0', null, 'Malang'], [$order->customer_name, $order->customer_phone, $order->ip_address, $order->shipping_address['city']]);
        $this->assertArrayNotHasKey('street', $order->shipping_address);
        $this->assertSame(PrivacyRequest::COMPLETED, $request->fresh()->status);
    }

    public function test_erase_removes_app_devices_and_revokes_sign_in_with_apple(): void
    {
        Notification::fake();
        Http::fake(['appleid.apple.com/auth/revoke' => Http::response()]);
        config(['services.mobile_app.ios_bundle_id' => 'com.tuffero.app', 'services.mobile_app.apple_team_id' => 'TEAM123456',
            'services.mobile_app.apple_key_id' => 'KEY1234567', 'services.mobile_app.apple_key_path' => base_path('tests/fixtures/mobile-app/test-apple.p8.pem')]);
        $customer = $this->staff(null);
        $customer->forceFill(['apple_sub' => 'apple-001', 'apple_refresh_token' => 'apple-refresh-1'])->save();
        $device = new AppDevice;
        $device->forceFill(['user_id' => $customer->id, 'installation_id' => 'uji-pemasangan-0001', 'platform' => 'ios', 'token' => 'fcm-1', 'token_hash' => AppDevice::hashToken('fcm-1')])->save();

        // Pelanggan mengajukan sendiri dari aplikasi (halaman Akun), lalu Super Admin memproses.
        $this->actingAs($customer)->postJson('/api/v1/account/privacy-requests', ['type' => 'erase'])->assertCreated();
        $this->actingAs($this->staff('super-admin'))->postJson('/api/v1/admin/privacy-requests/'.PrivacyRequest::sole()->public_id.'/process')->assertOk();

        $this->assertNull(User::find($customer->id));
        $this->assertDatabaseCount('app_devices', 0);
        Http::assertSent(fn ($r) => $r->url() === 'https://appleid.apple.com/auth/revoke' && $r['token'] === 'apple-refresh-1' && $r['client_id'] === 'com.tuffero.app');
    }
}
