<?php

namespace Tests\Feature;

use App\Mail\CustomerOrderUpdate;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CancellationService;
use App\Services\ConnectionChannels;
use App\Services\OrderStatusService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Master koneksi pelanggan (D-156): WhatsApp saja, email saja, keduanya, mati, atau ikut APP_ENV. */
class ConnectionChannelsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 20]);
    }

    private function mode(string $value): void
    {
        Setting::where('key', ConnectionChannels::KEY)->update(['value' => $value]);
    }

    private function paidOrder(): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 1])->assertOk();

        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt',
            'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        return app(OrderStatusService::class)->markPaid(Order::where('public_ref', $ref)->firstOrFail());
    }

    /** @return array<string, mixed> */
    private function submit(Order $order, string $contact): array
    {
        return $this->withSession(["order_access.{$order->public_ref}" => true])
            ->postJson("/api/v1/orders/{$order->public_ref}/cancellation", [
                'order_number' => $order->order_number, 'contact' => $contact, 'reason_code' => 'changed_mind', 'reason' => 'Tidak jadi',
            ])->assertCreated()->json('data');
    }

    public function test_auto_follows_the_environment_default_and_unknown_values_fall_back(): void
    {
        $this->assertSame('auto', Setting::where('key', ConnectionChannels::KEY)->value('value'));

        foreach (['local' => 'both', 'production' => 'both', 'development' => 'email', 'staging' => 'email'] as $env => $expected) {
            config(['connection.defaults.testing' => null]);
            $this->app['env'] = $env;
            $this->assertSame($expected, ConnectionChannels::mode(), $env);
        }

        $this->app['env'] = 'qa-lain';
        $this->assertSame('both', ConnectionChannels::mode(), 'APP_ENV yang tidak ada di tabel memakai fallback.');

        $this->mode('whatsapp');
        $this->assertSame('whatsapp', ConnectionChannels::mode(), 'Pilihan Super Admin menimpa lingkungan.');
        $this->mode('rusak');
        $this->assertSame('both', ConnectionChannels::mode(), 'Nilai tidak sah tidak mematikan koneksi.');
    }

    public function test_contact_links_follow_the_master(): void
    {
        $order = $this->paidOrder();
        $url = "/api/v1/orders/{$order->public_ref}";

        foreach (['both' => [true, true], 'whatsapp' => [true, false], 'email' => [false, true], 'off' => [false, false]] as $mode => [$wa, $mail]) {
            $this->mode($mode);
            $contact = $this->withSession(["order_access.{$order->public_ref}" => true])->getJson($url)->json('data.cancellation.contact');

            if ($mode === 'both') {
                $this->assertNull($contact, 'Tanpa pengajuan belum ada tombol.');
                $this->submit($order, $order->customer_phone);
                $contact = $this->withSession(["order_access.{$order->public_ref}" => true])->getJson($url)->json('data.cancellation.contact');
            }

            $this->assertSame($wa, $contact['whatsapp'] !== null, $mode);
            $this->assertSame($mail, $contact['email'] !== null, $mode);
        }
    }

    public function test_submit_response_picks_an_allowed_channel_or_none(): void
    {
        $cases = [
            ['both', 'email', 'email'],
            ['whatsapp', 'email', 'whatsapp'], // email dimatikan: jatuh ke WhatsApp
            ['email', 'whatsapp', 'email'],    // WhatsApp dimatikan: jatuh ke email
            ['off', 'whatsapp', null],
        ];

        foreach ($cases as [$mode, $contactKind, $expected]) {
            $this->mode($mode);
            $order = $this->paidOrder();
            $data = $this->submit($order, $contactKind === 'email' ? $order->customer_email : $order->customer_phone);

            $this->assertSame($expected, $data['channel'], $mode);
            $this->assertSame($expected === null, $data['contact_url'] === null, $mode);
        }
    }

    public function test_automatic_emails_follow_the_master(): void
    {
        foreach (['both' => 1, 'email' => 1, 'whatsapp' => 0, 'off' => 0] as $mode => $sent) {
            Mail::fake();
            $this->mode($mode);
            $order = $this->paidOrder();
            // Email otomatis hanya untuk member; tamu lewat WhatsApp saja (D-160).
            $order->update(['user_id' => User::factory()->create()->id]);
            app(CancellationService::class)->submit($order, ['reason' => 'Salah pesan', 'channel' => 'email']);

            Mail::assertQueuedCount($sent);
            if ($sent) {
                Mail::assertQueued(CustomerOrderUpdate::class);
            }
        }
    }

    public function test_only_the_super_admin_changes_the_master_and_values_are_validated(): void
    {
        $store = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $store->assignRole('store-admin');
        $super = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $super->assignRole('super-admin');
        $path = '/api/v1/admin/settings/'.ConnectionChannels::KEY;

        $this->actingAs($store)->patchJson($path, ['value' => 'off'])->assertForbidden();
        $this->actingAs($super)->patchJson($path, ['value' => 'sms'])->assertStatus(422);
        $this->actingAs($super)->patchJson($path, ['value' => 'whatsapp'])->assertOk();
        $this->assertSame('whatsapp', ConnectionChannels::mode());

        $this->actingAs($super)->getJson('/api/v1/admin/settings')
            ->assertOk()
            ->assertJsonPath('data.environment.name', app()->environment())
            ->assertJsonStructure(['data' => ['environment' => ['connection_default']]]);
    }
}
