<?php

namespace Tests\Feature;

use App\Jobs\FetchDeliveryProof;
use App\Models\Order;
use App\Models\PrivacyRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Shipping\DeliveryProofService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Foto bukti terima kurir dari Biteship (D-234). */
class DeliveryProofTest extends TestCase
{
    use RefreshDatabase;

    private const PHOTO = 'https://imgproxy.sicepat.com/abc/photo.jpg';

    private const SIGNATURE = 'https://imgproxy.sicepat.com/abc/signature.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        config(['services.biteship.key' => 'test-key', 'services.biteship.webhook_secret' => 'hook-secret', 'services.biteship.proof_hosts' => 'imgproxy.sicepat.com']);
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

    private function shipment(string $status = 'delivered', ?int $userId = null, string $orderStatus = Order::COMPLETED): Shipment
    {
        $order = Order::create([
            'user_id' => $userId, 'public_ref' => (string) str()->uuid(), 'order_number' => 'TF-UJI-'.str()->random(6), 'access_token_hash' => str_repeat('a', 64),
            'idempotency_key' => 'kunci-'.str()->random(20), 'warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'customer_name' => 'Budi', 'customer_email' => 'budi@example.com',
            'customer_phone' => '+6281234567890', 'shipping_address' => ['street' => 'Jl. Uji 1', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'shipping_courier' => 'sicepat', 'shipping_service' => 'reg', 'status' => $orderStatus, 'payment_status' => 'paid',
            'shipping_status' => 'shipped', 'subtotal' => 50000, 'discount_total' => 0, 'shipping_fee' => 10000, 'total' => 60000, 'expires_at' => now()->addHour(),
        ]);

        return Shipment::forceCreate(['order_id' => $order->id, 'provider' => 'biteship', 'provider_order_id' => 'bt-'.$order->id, 'courier_code' => 'sicepat', 'service_code' => 'reg',
            'waybill_id' => 'WYB-'.$order->id, 'status' => $status, 'shipping_fee' => 10000, 'shipped_at' => now()]);
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(200, 150);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    /** @param list<string> $urls */
    private function fakeBiteship(array $urls, ?string $image = null): void
    {
        Http::fake([
            'api.biteship.com/v1/orders/*' => Http::response(['success' => true, 'status' => 'delivered', 'courier' => ['history' => [
                ['status' => 'picked', 'note' => 'Diambil'],
                ['status' => 'delivered', 'note' => 'Item has been delivered.', 'images' => $urls ? [['type' => 'proof_of_delivery', 'images_urls' => $urls]] : []],
            ]]]),
            // Fungsi, bukan satu respons: isi respons dibaca sebagai stream, jadi tiap unduhan butuh respons baru.
            'imgproxy.sicepat.com/*' => fn () => Http::response($image ?? $this->jpeg(), 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    public function test_delivered_webhook_queues_the_proof_job_once(): void
    {
        Queue::fake();
        $shipment = $this->shipment('dropping_off', orderStatus: Order::SHIPPED);
        $body = ['event' => 'order.status', 'order_id' => $shipment->provider_order_id, 'status' => 'delivered'];

        $this->postJson('/api/v1/webhooks/biteship', $body, ['X-Biteship-Secret' => 'hook-secret'])->assertOk();
        $this->postJson('/api/v1/webhooks/biteship', $body, ['X-Biteship-Secret' => 'hook-secret'])->assertOk();

        Queue::assertPushed(FetchDeliveryProof::class, 1);
        Queue::assertPushed(FetchDeliveryProof::class, fn (FetchDeliveryProof $job) => $job->shipmentId === $shipment->id);
        $this->assertSame(Order::COMPLETED, Order::find($shipment->order_id)->status);
    }

    public function test_photos_are_stored_as_webp_on_the_private_disk_and_a_second_run_changes_nothing(): void
    {
        $this->fakeBiteship([self::PHOTO, self::SIGNATURE]);
        $shipment = $this->shipment();
        $proofs = app(DeliveryProofService::class);

        $this->assertSame('stored', $proofs->fetch($shipment));
        $paths = $shipment->fresh()->delivery_proofs;
        $this->assertCount(2, $paths);
        foreach ($paths as $path) {
            $this->assertStringStartsWith("delivery-proofs/{$shipment->id}/", $path);
            $this->assertSame('image/webp', getimagesizefromstring(Storage::disk('local')->get($path))['mime']);
        }

        $this->assertSame('skipped', $proofs->fetch($shipment->fresh()));
        $this->assertSame($paths, $shipment->fresh()->delivery_proofs);
        $this->assertCount(2, Storage::disk('local')->allFiles("delivery-proofs/{$shipment->id}"));
    }

    public function test_hosts_outside_the_allowlist_and_non_images_are_skipped(): void
    {
        $this->fakeBiteship(['https://evil.example.com/a.jpg', 'http://imgproxy.sicepat.com/a.jpg', 'https://imgproxy.sicepat.com:8443/a.jpg']);
        $shipment = $this->shipment();

        $this->assertSame('none', app(DeliveryProofService::class)->fetch($shipment));
        $this->assertNull($shipment->fresh()->delivery_proofs);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'evil.example.com'));

        $this->fakeBiteship([self::PHOTO], '<svg onload="alert(1)"></svg>');
        $this->assertSame('none', app(DeliveryProofService::class)->fetch($shipment));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_redirect_is_followed_only_to_an_allowed_host(): void
    {
        config(['services.biteship.proof_hosts' => 'general.jntexpress.id,jmsfile.jntexpress.id']);
        Http::fake([
            'general.jntexpress.id/ok' => Http::response('', 302, ['Location' => 'https://jmsfile.jntexpress.id/photo.jpg']),
            'general.jntexpress.id/evil' => Http::response('', 302, ['Location' => 'https://evil.example.com/a.jpg']),
            'jmsfile.jntexpress.id/*' => Http::response($this->jpeg(), 200),
        ]);
        $this->fakeBiteship(['https://general.jntexpress.id/ok', 'https://general.jntexpress.id/evil']);
        $shipment = $this->shipment();

        $this->assertSame('stored', app(DeliveryProofService::class)->fetch($shipment));
        $this->assertCount(1, $shipment->refresh()->delivery_proofs);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'evil.example.com'));
    }

    public function test_the_hourly_command_fills_recent_deliveries_that_have_no_photo(): void
    {
        $this->fakeBiteship([self::PHOTO]);
        $recent = $this->shipment();
        $recent->forceFill(['delivered_at' => now()->subDay()])->save();
        $old = $this->shipment();
        $old->forceFill(['delivered_at' => now()->subDays(8)])->save();

        $this->artisan('shipments:fetch-proof')->expectsOutput('1 dari 1 pengiriman mendapat foto bukti.')->assertExitCode(0);

        $this->assertCount(1, $recent->fresh()->delivery_proofs);
        $this->assertNull($old->fresh()->delivery_proofs);
    }

    public function test_the_job_retries_while_biteship_has_no_photo_yet(): void
    {
        $this->fakeBiteship([]);
        $shipment = $this->shipment();

        $this->assertSame('pending', app(DeliveryProofService::class)->fetch($shipment));
        $this->assertSame('skipped', app(DeliveryProofService::class)->fetch($this->shipment('dropping_off', orderStatus: Order::SHIPPED)));

        $job = (new FetchDeliveryProof($shipment->id))->withFakeQueueInteractions();
        $job->handle(app(DeliveryProofService::class));
        $job->assertReleased(60);

        // Biteship galat: job dicoba lagi, tidak melempar galat (antrean sync tidak boleh menggagalkan webhook).
        Http::fake(['api.biteship.com/v1/orders/*' => Http::response(['success' => false], 500)]);
        $job = (new FetchDeliveryProof($shipment->id))->withFakeQueueInteractions();
        $job->handle(app(DeliveryProofService::class));
        $job->assertReleased(60);
    }

    public function test_only_order_viewers_can_open_the_photos_and_only_for_that_order(): void
    {
        $this->fakeBiteship([self::PHOTO]);
        $shipment = $this->shipment();
        $other = $this->shipment();
        app(DeliveryProofService::class)->fetch($shipment);
        $ref = Order::find($shipment->order_id)->public_ref;

        $admin = $this->staff('store-admin');
        $urls = $this->actingAs($admin)->getJson("/api/v1/admin/orders/{$ref}")->assertOk()->json('data.delivery_proofs');
        $this->assertSame([url("/api/v1/admin/orders/{$ref}/delivery-proofs/0")], $urls);

        $this->actingAs($admin)->get("/api/v1/admin/orders/{$ref}/delivery-proofs/0")
            ->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($admin)->get("/api/v1/admin/orders/{$ref}/delivery-proofs/1")->assertNotFound();
        $this->actingAs($admin)->get('/api/v1/admin/orders/'.Order::find($other->order_id)->public_ref.'/delivery-proofs/0')->assertNotFound();

        $this->actingAs($this->staff('warehouse'))->get("/api/v1/admin/orders/{$ref}/delivery-proofs/0")->assertForbidden();
    }

    /** D-236: pemilik pesanan (tautan bertoken atau akun) melihat fotonya sendiri; orang lain dan pesanan lain tidak. */
    public function test_the_order_owner_sees_the_photos_on_the_store_order_page(): void
    {
        $this->fakeBiteship([self::PHOTO]);
        $shipment = $this->shipment();
        $other = $this->shipment();
        app(DeliveryProofService::class)->fetch($shipment);
        $order = Order::find($shipment->order_id);
        $order->forceFill(['access_token_hash' => hash('sha256', 'token-pemilik')])->save();
        $owner = ['X-Order-Token' => 'token-pemilik'];

        $this->getJson("/api/v1/orders/{$order->public_ref}", $owner)->assertOk()->assertJsonPath('data.delivery_proof_count', 1);
        $this->get("/api/v1/orders/{$order->public_ref}/delivery-proofs/0", $owner)
            ->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get("/api/v1/orders/{$order->public_ref}/delivery-proofs/1", $owner)->assertNotFound();
        $this->get("/api/v1/orders/{$order->public_ref}/delivery-proofs/0", ['X-Order-Token' => 'salah'])->assertNotFound();
        $this->get('/api/v1/orders/'.Order::find($other->order_id)->public_ref.'/delivery-proofs/0', $owner)->assertNotFound();

        $member = User::factory()->create();
        $mine = $this->shipment(userId: $member->id);
        app(DeliveryProofService::class)->fetch($mine);
        $ref = Order::find($mine->order_id)->public_ref;
        $this->actingAs($member)->get("/api/v1/orders/{$ref}/delivery-proofs/0")->assertOk();
        $this->actingAs(User::factory()->create())->get("/api/v1/orders/{$ref}/delivery-proofs/0")->assertNotFound();
    }

    public function test_erasing_customer_data_deletes_the_photos(): void
    {
        Notification::fake();
        $this->fakeBiteship([self::PHOTO]);
        $customer = $this->staff(null);
        $shipment = $this->shipment(userId: $customer->id);
        app(DeliveryProofService::class)->fetch($shipment);
        $this->assertCount(1, Storage::disk('local')->allFiles("delivery-proofs/{$shipment->id}"));

        $this->actingAs($customer)->postJson('/api/v1/account/privacy-requests', ['type' => 'erase'])->assertCreated();
        $this->actingAs($this->staff('super-admin'))->postJson('/api/v1/admin/privacy-requests/'.PrivacyRequest::sole()->public_id.'/process')->assertOk();

        $this->assertNull($shipment->fresh()->delivery_proofs);
        $this->assertSame([], Storage::disk('local')->allFiles("delivery-proofs/{$shipment->id}"));
    }
}
