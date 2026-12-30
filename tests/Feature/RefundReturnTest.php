<?php

namespace Tests\Feature;

use App\Mail\CustomerOrderUpdate;
use App\Models\AuditLog;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\Refund;
use App\Models\RefundReturn;
use App\Models\Setting;
use App\Models\SupportChat;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CustomerNotifier;
use App\Services\RefundReturnService;
use App\Services\RevenueService;
use App\Services\Shipping\BiteshipShippingProvider;
use App\Services\Shipping\ShippingProvider;
use App\Services\SupportChatService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\OpensRefundForm;
use Tests\TestCase;

/** D-239: resi retur Biteship setelah ACC Admin Toko. Tarif uji: SiCepat Rp11.000 per kg. */
class RefundReturnTest extends TestCase
{
    use OpensRefundForm, RefreshDatabase;

    private const EMAIL = 'budi@example.com';

    private const FEE = 11000;

    private User $cs;

    private User $admin;

    private User $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        config(['services.biteship.key' => 'test-key', 'services.biteship.webhook_secret' => 'hook-secret']);
        Setting::where('key', 'refund.return_label_enabled')->update(['value' => '1']);
        Warehouse::where('code', 'MLG')->update(['address' => 'Jl. Gudang 1, Malang', 'postal_code' => '65151', 'phone' => '081252507880']);

        $variant = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true])->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 100]);

        [$this->cs, $this->admin, $this->warehouse] = array_map(function (string $role) {
            $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
            $user->assignRole($role);

            return $user;
        }, ['customer-service', 'store-admin', 'warehouse']);
    }

    private function received(): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => 2])->assertOk();
        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji', 'customer_email' => self::EMAIL, 'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt', 'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        $order = Order::where('public_ref', $ref)->firstOrFail();
        $order->forceFill(['status' => Order::COMPLETED, 'payment_status' => 'paid', 'paid_at' => now()->subDays(3)])->save();
        $order->shipment()->create(['provider' => 'manual', 'courier_code' => 'jnt', 'service_code' => 'ez', 'waybill_id' => 'RESI1', 'status' => 'delivered', 'shipping_fee' => 10000, 'delivered_at' => now()->subDay()]);

        return $order->fresh();
    }

    private function file(Order $order, array $override = [])
    {
        $this->openForm($order);

        return $this->withHeader('Idempotency-Key', 'rf-'.str()->random(16))->postJson('/api/v1/refunds', [
            'order_number' => $order->order_number, 'contact' => self::EMAIL, 'reason_type' => 'wrong_item', 'customer_choice' => 'refund', 'evidence_count' => 1,
            'description' => 'Varian yang datang bukan yang dipesan.', 'contact_preference' => 'whatsapp', 'items' => [['id' => 1, 'quantity' => 1]], 'terms' => true,
            'return_courier' => 'sicepat', 'return_service' => 'reg', 'return_fee' => self::FEE,
            ...$override,
        ]);
    }

    private function act(User $user, Refund $refund, string $action, array $body = [])
    {
        return $this->actingAs($user)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/{$action}", $body);
    }

    private function fakeBiteship(int $status = 200): void
    {
        $n = 0;
        Http::fake([
            'api.biteship.com/v1/orders/*/cancel' => Http::response(['success' => true]),
            'api.biteship.com/v1/orders' => function () use (&$n, $status) {
                $n++;

                return $status === 200
                    ? Http::response(['success' => true, 'id' => "bt-ret-{$n}", 'status' => 'confirmed', 'courier' => ['waybill_id' => "RET-{$n}", 'routing_code' => 'MLG-01']])
                    : Http::response(['success' => false, 'code' => 40002001, 'error' => 'Pickup not available'], $status);
            },
        ]);
    }

    /** Pengajuan sampai tepat sebelum keputusan. */
    private function reviewed(array $override = []): Refund
    {
        $this->file($this->received(), $override)->assertCreated();
        $refund = Refund::latest('id')->firstOrFail();
        $this->act($this->cs, $refund, 'evidence', ['result' => 'received', 'channel' => 'whatsapp', 'note' => 'Lengkap'])->assertOk();

        return $refund;
    }

    private function approved(array $override = []): Refund
    {
        $refund = $this->reviewed($override);
        $this->act($this->admin, $refund, 'approve', ['approved_amount' => 50000])->assertOk()->assertJsonPath('data.label_problem', null);

        return $refund->fresh();
    }

    private function webhook(string $id, string $status): void
    {
        $this->postJson('/api/v1/webhooks/biteship', ['event' => 'order.status', 'order_id' => $id, 'status' => $status], ['X-Biteship-Secret' => 'hook-secret'])->assertOk();
    }

    public function test_the_customer_picks_a_return_courier_and_the_server_recomputes_it(): void
    {
        $order = $this->openForm($this->received());
        $base = ['order_number' => $order->order_number, 'contact' => self::EMAIL];

        $lookup = $this->postJson('/api/v1/refunds/lookup', $base)->assertOk();
        // D-270: semua jenis selain barang kurang dikirim balik.
        $this->assertSame(['damaged', 'wrong_item', 'not_fit_for_consumption', 'return_unopened', 'other'], $lookup->json('data.return_reasons'));
        $this->assertSame('Jl. Uji 1, Klojen, Malang, Jawa Timur', $lookup->json('data.pickup'));

        $rates = $this->postJson('/api/v1/refunds/return-rates', $base + ['reason_type' => 'wrong_item', 'items' => [['id' => 1, 'quantity' => 1]]])->assertOk()->json('data');
        $this->assertSame(['store', 50000], [$rates['payer'], $rates['value']]);
        $this->assertSame(self::FEE, collect($rates['rates'])->firstWhere('courier', 'sicepat')['fee']);
        $this->postJson('/api/v1/refunds/return-rates', ['contact' => 'orang.lain@example.com'] + $base + ['reason_type' => 'wrong_item', 'items' => [['id' => 1, 'quantity' => 1]]])->assertJsonValidationErrors(['order' => 'not_found']);
        $this->postJson('/api/v1/refunds/return-rates', $base + ['reason_type' => 'missing_item', 'items' => [['id' => 1, 'quantity' => 1]]])->assertJsonValidationErrors(['return' => 'return_not_needed']);
        $this->assertSame('customer', $this->postJson('/api/v1/refunds/return-rates', $base + ['reason_type' => 'return_unopened', 'items' => [['id' => 1, 'quantity' => 1]]])->assertOk()->json('data.payer'));

        // D-280: perkiraan per kurir dipotong ongkir retur hanya bila pelanggan yang menanggungnya.
        $total = fn (string $reason) => collect($this->postJson('/api/v1/refunds/return-rates', $base + ['reason_type' => $reason, 'items' => [['id' => 1, 'quantity' => 1]]])->assertOk()->json('data.rates'))->firstWhere('courier', 'sicepat')['total'];
        $full = $rates['estimate']['total'];
        $this->assertSame([$full, $full - self::FEE], [$total('wrong_item'), $total('return_unopened')]);

        // D-284: termurah dulu, dan tautan peta hanya memuat kecamatan dan kota, bukan nama jalan.
        $this->assertSame(['sicepat', 'jnt'], array_column($rates['rates'], 'courier'));
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=SiCepat+Ekspres+Klojen%2C+Malang', $rates['rates'][0]['nearby_url']);

        $this->file($order, ['return_courier' => null])->assertJsonValidationErrors(['return' => 'return_courier_required']);
        $this->file($order, ['return_service' => 'palsu'])->assertJsonValidationErrors(['return' => 'return_courier_required']);
        $this->assertSame(0, Refund::count());

        $this->file($order)->assertCreated();
        $return = RefundReturn::firstOrFail();
        $this->assertSame([self::FEE, 'store', 500, 'pending', null], [$return->fee, $return->payer, $return->weight_gram, $return->status, $return->waybill_id]);
    }

    public function test_damaged_food_is_sent_back_at_tuffero_cost_after_the_packing_notice(): void
    {
        $order = $this->received();
        $order->items()->update(['unit_price' => 5500, 'line_total' => self::FEE]);

        // Retur utuh: ongkir pelanggan harus lebih kecil dari nilai barang dan sama dengan yang dilihatnya.
        $this->file($order, ['reason_type' => 'return_unopened'])->assertJsonValidationErrors(['return' => 'return_fee_too_high']);
        $this->file($order, ['reason_type' => 'damaged', 'packing_ack' => false])->assertJsonValidationErrors(['packing_ack' => 'packing_required']);
        $this->file($order, ['reason_type' => 'not_fit_for_consumption'])->assertJsonValidationErrors(['packing_ack' => 'packing_required']);
        $this->assertSame(0, Refund::count());

        // Ongkir Tuffero, jadi nilai barang yang lebih kecil dari ongkir tidak membatasi dan dana tidak dipotong.
        $this->file($order, ['reason_type' => 'damaged', 'packing_ack' => true, 'items' => [['id' => 1, 'quantity' => 2]]])->assertCreated();
        $this->assertSame('store', RefundReturn::firstOrFail()->payer);
        $this->assertSame(0, Refund::firstOrFail()->return_fee);
    }

    public function test_the_customer_tracks_the_return_parcel_and_keeps_the_waybill_after_it_arrives(): void
    {
        Http::fake(['api.biteship.com/v1/trackings/RET-1/couriers/sicepat' => Http::response(['success' => true, 'history' => [
            ['note' => 'Diterima di hub Malang', 'status' => 'dropping_off', 'updated_at' => '2026-12-24T10:00:00+07:00'],
            ['note' => 'Diambil kurir', 'status' => 'picked', 'updated_at' => '2026-12-23T10:00:00+07:00'],
        ]])]);
        $this->fakeBiteship();
        $refund = $this->reviewed();
        $url = "/api/v1/orders/{$refund->order->public_ref}";
        $track = "{$url}/returns/{$refund->refund_number}/tracking";
        $this->postJson('/api/v1/orders/lookup', ['order_number' => $refund->order->order_number, 'contact' => self::EMAIL])->assertOk();
        $this->getJson($track)->assertNotFound();

        $this->act($this->admin, $refund, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->getJson($track)->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.events.0.note', 'Diterima di hub Malang');

        $this->webhook('bt-ret-1', 'delivered');
        $this->act($this->warehouse, $refund, 'received', ['condition' => 'good'])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.returns.0.waybill_id', 'RET-1')->assertJsonPath('data.returns.0.label_ready', false);

        // Tautan pesan (D-272) boleh melihat nomor dan riwayat, orang lain tidak.
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->getJson($track)->assertNotFound();
        $this->withSession(["order_view.{$refund->order->public_ref}" => true])->getJson($track)->assertOk();
    }

    public function test_only_the_cheapest_service_of_each_courier_can_be_used_for_a_return(): void
    {
        $order = $this->received();
        $rate = fn (string $courier, string $service, int $fee) => ['courier' => $courier, 'service' => $service, 'label' => "{$courier} {$service}", 'courier_name' => $courier, 'service_name' => $service, 'fee' => $fee, 'etd' => '1', 'etd_unit' => 'days'];
        $this->app->instance(ShippingProvider::class, new class([$rate('jnt', 'yes', 30000), $rate('sicepat', 'reg', 11000), $rate('jnt', 'ez', 9000), $rate('sicepat', 'best', 25000)]) implements ShippingProvider
        {
            public function __construct(private array $rates) {}

            public function rates(array $address, int $weightGram, bool $toWarehouse = false): array
            {
                return $this->rates;
            }
        });
        $this->openForm($order);

        $rates = $this->postJson('/api/v1/refunds/return-rates', ['order_number' => $order->order_number, 'contact' => self::EMAIL, 'reason_type' => 'wrong_item', 'items' => [['id' => 1, 'quantity' => 1]]])->assertOk()->json('data.rates');
        $this->assertSame([['jnt', 'ez', 9000], ['sicepat', 'reg', 11000]], array_map(fn (array $r) => [$r['courier'], $r['service'], $r['fee']], $rates));
        $this->file($order, ['return_courier' => 'jnt', 'return_service' => 'yes'])->assertJsonValidationErrors(['return' => 'return_courier_required']);
        $this->file($order, ['return_courier' => 'jnt', 'return_service' => 'ez'])->assertCreated();
        $this->assertSame(9000, RefundReturn::firstOrFail()->fee);
    }

    public function test_the_courier_on_the_way_to_the_pickup_is_shown_only_to_the_order_owner(): void
    {
        Http::fake(['api.biteship.com/v1/trackings/RET-1/couriers/sicepat' => Http::response(['success' => true, 'courier' => ['driver_name' => '<b>Andi</b>', 'driver_phone' => '0812-3456-7000'], 'history' => [
            ['note' => 'Kurir menuju lokasi', 'status' => 'picking_up', 'updated_at' => '2026-12-24T10:00:00+07:00'],
        ]])]);
        $this->fakeBiteship();
        $refund = $this->approved();
        $track = "/api/v1/orders/{$refund->order->public_ref}/returns/{$refund->refund_number}/tracking";
        $this->postJson('/api/v1/orders/lookup', ['order_number' => $refund->order->order_number, 'contact' => self::EMAIL])->assertOk();

        $this->getJson($track)->assertOk()->assertJsonPath('data.driver', null);
        $this->webhook('bt-ret-1', 'picking_up');
        $this->getJson($track)->assertOk()->assertJsonPath('data.driver', ['name' => 'Andi', 'phone' => '081234567000']);
        $this->webhook('bt-ret-1', 'picked');
        $this->getJson($track)->assertOk()->assertJsonPath('data.driver', null);

        // Tautan pesan (D-272) melihat posisi paket, tetapi tidak nama dan nomor kurir.
        RefundReturn::query()->update(['status' => 'picking_up']);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withSession(["order_view.{$refund->order->public_ref}" => true])->getJson($track)->assertOk()->assertJsonPath('data.driver', null)->assertJsonPath('data.events.0.status', 'picking_up');
    }

    public function test_an_expired_return_waybill_is_not_shown_or_tracked(): void
    {
        $this->fakeBiteship();
        $refund = $this->approved();
        RefundReturn::where('refund_id', $refund->id)->update(['status' => RefundReturn::EXPIRED]);
        $url = "/api/v1/orders/{$refund->order->public_ref}";
        $this->postJson('/api/v1/orders/lookup', ['order_number' => $refund->order->order_number, 'contact' => self::EMAIL])->assertOk();

        $this->getJson($url)->assertOk()->assertJsonPath('data.returns.0.waybill_id', null);
        $this->getJson("{$url}/returns/{$refund->refund_number}/tracking")->assertNotFound();
    }

    public function test_the_label_appears_only_after_approval_and_only_for_the_order_owner(): void
    {
        Mail::fake();
        $this->fakeBiteship();
        $refund = $this->reviewed();
        $url = "/api/v1/orders/{$refund->order->public_ref}";
        $label = "{$url}/returns/{$refund->refund_number}/label";

        $this->postJson('/api/v1/orders/lookup', ['order_number' => $refund->order->order_number, 'contact' => self::EMAIL])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.returns.0.label_ready', false);
        $this->getJson($label)->assertNotFound();
        Http::assertNothingSent();

        $this->act($this->admin, $refund, 'approve', ['approved_amount' => 50000])->assertOk();
        Http::assertSent(fn (Request $r) => $r['reference_id'] === $refund->refund_number && $r['origin_postal_code'] === 65111 && $r['destination_postal_code'] === 65151
            && $r['origin_contact_phone'] === '081234567890' && $r['destination_address'] === 'Jl. Gudang 1, Malang' && $r['courier_company'] === 'sicepat' && $r['origin_collection_method'] === 'pickup');

        $this->getJson($url)->assertOk()->assertJsonPath('data.returns.0.label_ready', true);
        $data = $this->getJson($label)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');
        $this->assertSame(['RET-1', 'Budi Uji', 'Tuffero Bakery'], [$data['waybill_id'], $data['sender']['name'], $data['recipient']['name']]);
        // Susunan resi kirim Tuffero: nama kurir, kode layanan, tabel barang (nama, varian, SKU), tanpa alamat lengkap pengirim.
        $this->assertSame(['SICEPAT', 'Jawa Timur Malang 65111', 'NAS-01', 1], [$data['courier_name'], $data['sender']['place'], $data['items'][0]['sku'], $data['qty_total']]);
        $this->assertArrayNotHasKey('address', $data['sender']);
        // Tamu tetap dikabari lewat email, tanpa tautan bertoken.
        Mail::assertQueued(CustomerOrderUpdate::class, fn ($mail) => $mail->messageKey === 'refund_return_label');

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->getJson($label)->assertNotFound();
    }

    public function test_the_money_waits_for_the_goods_and_the_customer_paid_return_fee_is_deducted(): void
    {
        $this->fakeBiteship();
        $refund = $this->approved(['reason_type' => 'return_unopened']);
        $share = intdiv((int) $refund->order->shipping_fee, 2);
        $this->assertGreaterThan(0, $share);
        $total = 50000 + $share - self::FEE;
        $this->assertSame([$share, self::FEE, $total], [$refund->shipping_amount, $refund->return_fee, $refund->totalRefund()]);

        $attention = fn (User $user) => collect($this->actingAs($user)->getJson('/api/v1/admin/dashboard')->json('data.attention'))->pluck('count', 'key');
        $this->assertFalse($attention($this->cs)->has('refund_payout'));
        $this->act($this->cs, $refund, 'refunded', ['reference' => 'TRF-1'])->assertJsonValidationErrors('refund');
        $this->act($this->cs, $refund, 'received', ['condition' => 'good'])->assertForbidden();

        $this->webhook('bt-ret-1', 'picked');
        $this->webhook('bt-ret-1', 'delivered');
        $this->webhook('bt-ret-1', 'delivered');
        $this->assertSame(1, $this->warehouse->notifications()->where('data->event', 'refund_return_arrived')->count());
        $this->assertSame(1, $attention($this->warehouse)['refund_return_check']);

        $row = $this->actingAs($this->warehouse)->getJson('/api/v1/admin/refund-returns')->assertOk();
        $this->assertSame('RET-1', $row->json('data.items.0.waybill_id'));
        foreach (['50000', '39000', '081234567890', self::EMAIL, 'Jl. Uji'] as $private) {
            $this->assertStringNotContainsString($private, $row->getContent());
        }

        $this->travel(5)->days();
        $this->flushSession();
        $this->act($this->warehouse, $refund, 'received', ['condition' => 'good'])->assertOk();
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $refund->fresh()->due_at->timestamp, 5);
        $this->act($this->warehouse, $refund, 'received', ['condition' => 'problem', 'note' => 'x'])->assertUnprocessable();
        $this->assertSame(1, $attention($this->cs)['refund_payout']);

        $this->act($this->cs, $refund, 'refunded', ['reference' => 'TRF-1'])->assertOk();
        $range = [now()->subHour(), now()->addHour()];
        $this->assertSame($total, app(RevenueService::class)->claimRefunds($range)['return']);
        // Pelanggan menanggung ongkir retur: potongan di dana sama dengan biaya kurirnya.
        $finance = app(RevenueService::class)->orderBreakdown($refund->order);
        $this->assertContains($total, $finance);
        $this->assertContains(10000 + self::FEE, $finance);
    }

    public function test_the_return_page_opens_by_refund_number_for_the_checker_with_evidence_but_no_contact(): void
    {
        Storage::fake('local');
        $this->fakeBiteship();
        $refund = $this->approved();
        Storage::disk('local')->put('refund-evidence/uji.jpg', 'jpg');
        $refund->forceFill(['evidence_files' => [['path' => 'refund-evidence/uji.jpg', 'mime' => 'image/jpeg']]])->save();
        $number = $refund->refund_number;

        $page = $this->actingAs($this->warehouse)->getJson("/api/v1/admin/refund-returns/{$number}")->assertOk()
            ->assertJsonPath('data.refund_number', $number)
            ->assertJsonPath('data.can_check', true)
            ->assertJsonPath('data.can_view_refund', false)
            ->assertJsonPath('data.evidence_files.0.url', "/api/v1/admin/refund-returns/{$refund->public_ref}/evidence/0");
        foreach (['50000', '081234567890', self::EMAIL, 'Jl. Uji', 'Varian yang datang'] as $private) {
            $this->assertStringNotContainsString($private, $page->getContent());
        }
        $this->actingAs($this->warehouse)->get("/api/v1/admin/refund-returns/{$refund->public_ref}/evidence/0")->assertOk();
        // Gudang tetap tidak bisa membuka rincian refund (kontak, nominal) maupun bukti lewat jalur refund.
        $this->actingAs($this->warehouse)->getJson("/api/v1/admin/refunds/{$number}")->assertForbidden();
        $this->actingAs($this->warehouse)->get("/api/v1/admin/refunds/{$refund->public_ref}/evidence/0")->assertForbidden();
        $this->actingAs($this->cs)->getJson("/api/v1/admin/refund-returns/{$number}")->assertForbidden();

        // Admin Toko membuka rincian refund lewat nomor maupun public_ref.
        $this->actingAs($this->admin)->getJson("/api/v1/admin/refunds/{$number}")->assertOk()->assertJsonPath('data.id', $refund->public_ref);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/refunds/RF0000-000000')->assertNotFound();

        $this->act($this->warehouse, $refund, 'received', ['condition' => 'good'])->assertOk();
        $this->actingAs($this->warehouse)->getJson("/api/v1/admin/refund-returns/{$number}")->assertJsonPath('data.can_check', false)->assertJsonPath('data.received_condition', 'good');

        $plain = $this->reviewed(['reason_type' => 'missing_item']);
        $this->actingAs($this->warehouse)->getJson("/api/v1/admin/refund-returns/{$plain->refund_number}")->assertNotFound();
    }

    public function test_damaged_goods_lock_the_money_until_the_store_admin_decides(): void
    {
        $this->fakeBiteship();
        $refund = $this->approved();

        $this->act($this->warehouse, $refund, 'received', ['condition' => 'problem'])->assertJsonValidationErrors('note');
        $this->act($this->warehouse, $refund, 'received', ['condition' => 'problem', 'note' => 'Segel sudah terbuka'])->assertOk();
        $this->act($this->cs, $refund, 'refunded', ['reference' => 'TRF-1'])->assertUnprocessable();
        $this->act($this->cs, $refund, 'cancel', ['note' => 'x'])->assertUnprocessable();
        $this->act($this->warehouse, $refund, 'received', ['condition' => 'good'])->assertUnprocessable();

        $this->act($this->admin, $refund, 'reject', ['reason' => 'Segel sudah terbuka'])->assertOk();
        $this->assertSame(Refund::REJECTED, $refund->fresh()->status);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/cancel'));

        $other = $this->approved();
        $this->act($this->warehouse, $other, 'received', ['condition' => 'problem', 'note' => 'Kardus penyok'])->assertOk();
        $this->act($this->admin, $other, 'received', ['condition' => 'good', 'note' => 'Produk aman'])->assertOk();
        $this->act($this->cs, $other, 'refunded', ['reference' => 'TRF-2'])->assertOk();
    }

    public function test_a_label_that_cannot_be_made_says_exactly_what_is_missing(): void
    {
        $this->fakeBiteship();
        $refund = $this->reviewed();
        config(['services.biteship.key' => null]);
        $problem = $this->act($this->admin, $refund, 'approve', ['approved_amount' => 50000])->assertOk()->json('data.label_problem');
        $this->assertStringContainsString('kunci API Biteship di server belum diisi', $problem);
        $this->assertStringNotContainsString('Gudang', $problem);

        config(['services.biteship.key' => 'test-key']);
        Warehouse::findOrFail($refund->order->warehouse_id)->forceFill(['phone' => null])->save();
        $this->act($this->admin, $refund, 'return-label')->assertUnprocessable()
            ->assertJsonPath('errors.status.0', fn (string $message) => str_contains($message, 'telepon belum diisi') && ! str_contains($message, 'kode pos'));
        Http::assertNothingSent();
    }

    public function test_a_failed_label_keeps_the_approval_and_can_be_issued_again_once(): void
    {
        $this->fakeBiteship(400);
        $refund = $this->reviewed();
        $problem = $this->act($this->admin, $refund, 'approve', ['approved_amount' => 50000])->assertOk()->json('data.label_problem');
        $this->assertStringContainsString('Pickup not available', $problem);
        $this->assertSame([Refund::APPROVED, 'pending'], [$refund->fresh()->status, $refund->returnShipment->status]);

        Http::swap(new Factory);
        $this->fakeBiteship();
        $this->act($this->cs, $refund, 'return-label')->assertForbidden();
        $this->act($this->admin, $refund, 'return-label')->assertOk();
        $this->act($this->admin, $refund, 'return-label')->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_an_unused_label_expires_and_the_next_one_gets_a_new_reference(): void
    {
        $this->fakeBiteship();
        $refund = $this->approved();
        $service = app(RefundReturnService::class);

        $this->assertSame(0, $service->expireDue());
        $this->travel(4)->days();
        $this->assertSame(1, $service->expireDue());
        $this->assertSame(0, $service->expireDue());
        $return = $refund->returnShipment()->first();
        $this->assertSame(['expired', null, false], [$return->status, $return->waybill_id, $return->labelReady()]);

        $this->flushSession();
        $this->act($this->admin, $refund, 'return-label')->assertOk();
        Http::assertSent(fn (Request $r) => ($r['reference_id'] ?? null) === $refund->refund_number.'-2');
        // Kabar terlambat tentang resi lama tidak mengubah resi baru.
        $this->webhook('bt-ret-1', 'delivered');
        $this->assertSame('confirmed', $return->fresh()->status);

        // Sudah diambil kurir: tidak kedaluwarsa dan tidak bisa ditutup di tengah jalan.
        $this->webhook('bt-ret-2', 'picked');
        $this->travel(4)->days();
        $this->flushSession();
        $this->assertSame(0, $service->expireDue());
        $this->act($this->admin, $refund, 'reject', ['reason' => 'x'])->assertUnprocessable();
    }

    public function test_cancelling_before_pickup_cancels_the_courier_order(): void
    {
        $this->fakeBiteship();
        $refund = $this->approved();

        $this->act($this->cs, $refund, 'cancel', ['note' => 'Pelanggan batal retur'])->assertOk();
        $this->assertSame([Refund::CANCELLED, 'cancelled'], [$refund->fresh()->status, $refund->returnShipment()->first()->status]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/orders/bt-ret-1/cancel'));
        $this->act($this->admin, $refund, 'return-label')->assertUnprocessable();
    }

    public function test_missing_items_need_only_the_video_and_self_sent_goods_are_still_checked(): void
    {
        Http::fake();
        $missing = $this->reviewed(['reason_type' => 'missing_item']);
        $this->act($this->admin, $missing, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->act($this->cs, $missing, 'refunded', ['reference' => 'TRF-1'])->assertOk();

        Setting::where('key', 'refund.return_label_enabled')->update(['value' => '0']);
        $refund = $this->reviewed(['return_courier' => null, 'return_service' => null, 'return_fee' => null]);
        $this->act($this->admin, $refund, 'approve', ['approved_amount' => 50000])->assertOk();
        // Centang CS tidak lagi membuka dana (D-270): barang yang dikirim sendiri tetap harus diperiksa pemegang refunds.receive.
        $this->act($this->cs, $refund, 'refunded', ['reference' => 'TRF-2', 'goods_received' => true])->assertJsonValidationErrors('refund');
        $this->act($this->cs, $refund, 'received', ['condition' => 'good'])->assertForbidden();
        $this->assertSame($refund->refund_number, $this->actingAs($this->warehouse)->getJson('/api/v1/admin/refund-returns')->json('data.items.0.refund_number'));
        $this->act($this->admin, $refund, 'return-label')->assertUnprocessable();
        $this->act($this->warehouse, $refund, 'received', ['condition' => 'good'])->assertOk();
        $this->act($this->cs, $refund, 'refunded', ['reference' => 'TRF-2'])->assertOk();
        $this->act($this->cs, $refund, 'refunded', ['reference' => 'TRF-2'])->assertUnprocessable();
        $this->assertSame([RefundReturn::SELF_SENT, 0], [RefundReturn::sole()->status, $refund->fresh()->return_fee]);
        Http::assertNothingSent();
    }

    public function test_every_type_except_missing_items_waits_for_the_goods(): void
    {
        $this->fakeBiteship();
        foreach (Refund::NEW_REASONS as $reason) {
            $refund = $this->approved(['reason_type' => $reason, 'packing_ack' => true]);
            $response = $this->act($this->cs, $refund, 'refunded', ['reference' => 'TRF']);
            $reason === 'missing_item' ? $response->assertOk() : $response->assertJsonValidationErrors('refund');
            $this->flushSession();
            Cache::flush(); // batas laju dan batas pesanan harian bukan yang diuji
            $this->travel(2)->days();
        }
        $this->assertEqualsCanonicalizing(Refund::SEND_BACK_REASONS, array_keys(RefundReturnService::PAYERS));
    }

    public function test_the_store_admin_can_waive_the_return_of_spoiled_food_with_a_reason(): void
    {
        $this->fakeBiteship();
        $spoiled = ['reason_type' => 'not_fit_for_consumption', 'packing_ack' => true];

        // Sebelum bukti lengkap belum bisa; hanya Admin Toko, dan alasannya wajib.
        $this->file($this->received(), $spoiled)->assertCreated();
        $early = Refund::latest('id')->firstOrFail();
        $this->act($this->admin, $early, 'waive-goods', ['note' => 'Berjamur'])->assertUnprocessable();

        $refund = $this->approved($spoiled);
        foreach ([$this->cs, $this->warehouse] as $user) {
            $this->act($user, $refund, 'waive-goods', ['note' => 'Berjamur'])->assertForbidden();
        }
        $this->act($this->admin, $refund, 'waive-goods')->assertJsonValidationErrors('note');
        $this->act($this->admin, $refund, 'waive-goods', ['note' => '<b></b>'])->assertJsonValidationErrors('note');
        $this->act($this->admin, $refund, 'waive-goods', ['note' => 'Kue berjamur, video jelas'])->assertOk();
        $this->act($this->admin, $refund, 'waive-goods', ['note' => 'Lagi'])->assertUnprocessable();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/orders/bt-ret-1/cancel'));
        $log = AuditLog::where('action', 'refund.goods_waived')->sole();
        $this->assertSame([$this->admin->id, 'Kue berjamur, video jelas'], [$log->actor_user_id, $log->changes['note']]);
        $this->assertSame(1, Refund::payable()->whereKey($refund->id)->count());
        $this->act($this->warehouse, $refund, 'received', ['condition' => 'good'])->assertUnprocessable();
        $this->act($this->admin, $refund, 'return-label')->assertUnprocessable();
        $this->act($this->cs, $refund, 'refunded', ['reference' => 'TRF-1'])->assertOk();

        // Dikecualikan sebelum disetujui: tidak ada resi yang dibuat.
        $before = $this->reviewed($spoiled);
        $this->act($this->admin, $before, 'waive-goods', ['note' => 'Basi'])->assertOk();
        $this->act($this->admin, $before, 'approve', ['approved_amount' => 50000])->assertOk()->assertJsonPath('data.label_problem', null);
        $this->assertSame('pending', $before->returnShipment()->first()->status);
        $this->act($this->cs, $before, 'refunded', ['reference' => 'TRF-2'])->assertOk();

        // Salah kirim, retur utuh, dan paket yang sudah di jalan tidak bisa dikecualikan.
        $this->flushSession();
        Cache::flush();
        $this->travel(2)->days();
        $this->act($this->admin, $this->approved(), 'waive-goods', ['note' => 'x'])->assertUnprocessable();
        $this->act($this->admin, $this->approved(['reason_type' => 'return_unopened']), 'waive-goods', ['note' => 'x'])->assertUnprocessable();
        $moving = $this->approved($spoiled);
        $this->webhook($moving->returnShipment->provider_order_id, 'picked');
        $this->act($this->admin, $moving, 'waive-goods', ['note' => 'x'])->assertUnprocessable();
        $this->assertNull($moving->fresh()->goods_waived_at);
    }

    public function test_goods_not_sent_in_seven_days_go_to_staff_after_one_reminder(): void
    {
        Mail::fake();
        $this->fakeBiteship();
        $service = app(RefundReturnService::class);
        $none = ['reminded' => 0, 'flagged' => 0];
        $refund = $this->approved();
        $moving = $this->approved();
        $this->webhook('bt-ret-2', 'picked');

        $this->travel(4)->days();
        $service->expireDue();
        $this->assertEquals($none, $service->closeOverdue());

        $this->travel(30)->hours();
        $this->assertEquals(['reminded' => 1] + $none, $service->closeOverdue());
        $this->assertEquals($none, $service->closeOverdue());
        Mail::assertQueued(CustomerOrderUpdate::class, fn ($mail) => $mail->messageKey === 'refund_send_reminder');

        $this->travel(2)->days();
        $this->assertEquals(['flagged' => 1] + $none, $service->closeOverdue());
        $this->assertEquals($none, $service->closeOverdue());
        $this->assertSame([Refund::APPROVED, Refund::APPROVED], [$refund->fresh()->status, $moving->fresh()->status]);
        $this->flushSession();
        $this->act($this->cs, $refund, 'refunded', ['reference' => 'TRF'])->assertUnprocessable();
        // Kurir tidak datang: Admin Toko membuat resi jemput baru, juga setelah batasnya lewat.
        $this->act($this->admin, $refund, 'return-label')->assertOk();
        $this->assertSame('confirmed', $refund->returnShipment()->first()->status);
    }

    public function test_a_missed_deadline_that_is_not_the_customers_fault_goes_to_staff(): void
    {
        $this->fakeBiteship(400);
        $service = app(RefundReturnService::class);
        $failed = $this->reviewed();
        $this->act($this->admin, $failed, 'approve', ['approved_amount' => 50000])->assertOk();
        Setting::where('key', 'refund.return_label_enabled')->update(['value' => '0']);
        $self = $this->approved(['return_courier' => null, 'return_service' => null, 'return_fee' => null]);

        $this->travel(8)->days();
        $this->assertEquals(['reminded' => 0, 'flagged' => 2], $service->closeOverdue());
        $this->assertSame(0, $service->closeOverdue()['flagged']);
        $this->assertSame([Refund::APPROVED, Refund::APPROVED], [$failed->fresh()->status, $self->fresh()->status]);
        $this->assertSame(2, $this->admin->notifications()->where('data->event', 'refund_return_problem')->count());
    }

    public function test_a_label_reissued_near_the_deadline_keeps_its_full_validity(): void
    {
        $this->fakeBiteship();
        $refund = $this->approved();
        $this->travel(6)->days();
        app(RefundReturnService::class)->expireDue();
        $this->flushSession();
        $this->act($this->admin, $refund, 'return-label')->assertOk();
        $this->assertEqualsWithDelta(now()->addDays(3)->timestamp, $refund->returnShipment()->first()->send_by->timestamp, 5);
    }

    public function test_approval_must_leave_money_after_the_return_fee(): void
    {
        $this->fakeBiteship();
        $refund = $this->reviewed(['reason_type' => 'return_unopened']);
        $share = intdiv((int) $refund->order->shipping_fee, 2);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/refunds/{$refund->public_ref}")->assertJsonPath('data.estimate', ['goods' => 50000, 'shipping' => $share, 'return_fee' => self::FEE, 'total' => 50000 + $share - self::FEE]);

        $this->act($this->admin, $refund, 'approve', ['approved_amount' => self::FEE, 'note' => 'Segel rusak'])->assertJsonValidationErrors('approved_amount');
        Http::assertNothingSent();
    }

    public function test_return_rates_swap_the_route_and_hide_services_without_pickup(): void
    {
        Http::fake(['*/v1/rates/couriers' => Http::response(['success' => true, 'pricing' => [
            ['courier_code' => 'jnt', 'courier_service_code' => 'ez', 'price' => 9000, 'available_collection_method' => ['drop_off']],
            ['courier_code' => 'sicepat', 'courier_service_code' => 'reg', 'price' => 8000, 'available_collection_method' => ['pickup']],
        ]])]);

        $provider = new BiteshipShippingProvider;
        $this->assertSame(['sicepat'], array_column($provider->rates(['postal_code' => '40111'], 500, true), 'courier'));
        Http::assertSent(fn (Request $r) => $r['origin_postal_code'] === 40111 && $r['destination_postal_code'] === 65151);
        $this->assertCount(2, $provider->rates(['postal_code' => '40111'], 500));
    }

    private function upload(Refund $refund)
    {
        return $this->postJson("/api/v1/refunds/{$refund->public_ref}/evidence", ['file' => UploadedFile::fake()->image('bukti.jpg', 300, 300)]);
    }

    public function test_the_label_is_made_when_the_customer_files_and_the_money_waits_for_the_goods(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->fakeBiteship();
        $order = $this->received();
        $this->file($order)->assertCreated();
        $refund = Refund::firstOrFail();
        // Tanpa bukti belum ada resi; bukti kedua tidak membuat order kurir kedua.
        Http::assertNothingSent();
        $this->upload($refund)->assertCreated()->assertJsonPath('data.label_created', true);
        $this->upload($refund)->assertCreated()->assertJsonPath('data.label_created', false);
        Http::assertSentCount(1);

        $return = $refund->returnShipment()->first();
        $this->assertSame([Refund::SUBMITTED, 'RET-1', 'store'], [$refund->fresh()->status, $return->waybill_id, $return->payer]);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $return->send_by->timestamp, 5);
        $this->assertDatabaseHas('order_status_histories', ['refund_id' => $refund->id, 'source' => 'system', 'reason' => 'Resi retur dibuat otomatis saat diajukan ('.$return->courier_label.').']);

        $url = "/api/v1/orders/{$order->public_ref}";
        $this->getJson($url)->assertOk()->assertJsonPath('data.returns.0.early_label', true)->assertJsonPath('data.returns.0.label_ready', true);
        $this->getJson("{$url}/returns/{$refund->refund_number}/label")->assertOk()->assertJsonPath('data.waybill_id', 'RET-1');

        // Bukti lengkap, tetapi dananya baru bisa disetujui setelah barang diperiksa dan sesuai.
        $this->act($this->cs, $refund, 'evidence', ['result' => 'received', 'channel' => 'website', 'note' => 'Lengkap'])->assertOk();
        $this->assertSame(0, Refund::decidable()->count());
        $this->act($this->admin, $refund, 'approve', ['approved_amount' => 50000])->assertJsonValidationErrors(['refund']);
        $this->webhook('bt-ret-1', 'delivered');
        $this->actingAs($this->warehouse)->getJson('/api/v1/admin/refund-returns')->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->act($this->warehouse, $refund, 'received', ['condition' => 'problem', 'note' => 'Isi kurang'])->assertOk();
        $this->act($this->admin, $refund, 'approve', ['approved_amount' => 50000])->assertJsonValidationErrors(['refund']);
        $this->act($this->admin, $refund, 'received', ['condition' => 'good', 'note' => 'Sudah cocok'])->assertOk();
        $this->assertSame(1, Refund::decidable()->count());
        $this->act($this->admin, $refund, 'approve', ['approved_amount' => 50000])->assertOk()->assertJsonPath('data.label_problem', null);

        $this->assertSame([Refund::APPROVED, 1], [$refund->fresh()->status, Refund::payable()->count()]);
        $this->assertContains("Refund {$refund->refund_number} disetujui, dana menunggu dikembalikan", $this->cs->fresh()->notifications->pluck('data.title')->all());
        Http::assertSentCount(1);
    }

    public function test_the_open_chat_shows_one_card_for_the_request_and_its_automatic_label(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->fakeBiteship();
        $order = $this->received();
        $this->file($order)->assertCreated();
        $refund = Refund::firstOrFail();
        // Form bisa diisi tanpa chat; di sini chatnya masih berjalan dengan kartu "diterima".
        $chat = SupportChat::where('order_id', $order->id)->where('status', SupportChat::OPEN)->first()
            ?? SupportChat::create(['public_id' => (string) str()->uuid(), 'guest_name' => 'Ani', 'guest_contact' => 'ani@example.test', 'token_hash' => str_repeat('a', 64), 'status' => SupportChat::OPEN, 'order_id' => $order->id, 'last_message_at' => now()]);
        $chat->messages()->delete();
        app(CustomerNotifier::class)->refund($refund, 'submitted');
        $received = $chat->messages()->sole();

        $this->upload($refund)->assertJsonPath('data.label_created', true);
        $card = $chat->messages()->sole();
        $this->assertSame($received->id, $card->replacedId());
        $this->assertSame("Pengajuan {$refund->refund_number} diterima dan resi retur siap dicetak", app(SupportChatService::class)->bodyText($card, 'id'));

        // Pembaruan kurir sebelum dijemput tidak mengulang kabar resi.
        $this->webhook('bt-ret-1', 'allocated');
        $this->webhook('bt-ret-1', 'picking_up');
        $this->assertSame([$card->id], $chat->messages()->pluck('id')->all());
    }

    public function test_the_automatic_label_needs_a_covered_reason_the_limit_and_both_settings(): void
    {
        Storage::fake('local');
        $this->fakeBiteship();
        $order = $this->received();
        $try = function (array $override = []) use ($order): bool {
            $this->file($order, $override)->assertCreated();
            $refund = Refund::latest('id')->firstOrFail();
            $made = $this->upload($refund)->assertCreated()->json('data.label_created');
            $refund->forceFill(['status' => Refund::CANCELLED])->save();

            return $made;
        };
        $limit = fn (int $value) => Setting::where('key', 'refund.auto_label_max')->update(['value' => (string) $value]);

        $this->assertFalse($try(['reason_type' => 'return_unopened']));
        $this->assertFalse($try(['reason_type' => 'other']));
        $this->assertFalse($try(['reason_type' => 'missing_item', 'return_courier' => null, 'return_service' => null]));
        $limit(49999);
        $this->assertFalse($try());
        $limit(0);
        $this->assertFalse($try());
        Http::assertNothingSent();

        // Batasnya untuk semua pengajuan pesanan ini: pengajuan kedua melewatinya.
        $limit(50000);
        $this->file($order)->assertCreated();
        $this->upload(Refund::latest('id')->firstOrFail())->assertJsonPath('data.label_created', true);
        $this->assertFalse($try());

        // Batasnya hanya diubah Super Admin.
        $this->actingAs($this->admin)->patchJson('/api/v1/admin/settings/refund.auto_label_max', ['value' => '900000'])->assertForbidden();
        $super = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $super->assignRole('super-admin');
        $this->actingAs($super)->patchJson('/api/v1/admin/settings/refund.auto_label_max', ['value' => '-1'])->assertUnprocessable();
        $this->actingAs($super)->patchJson('/api/v1/admin/settings/refund.auto_label_max', ['value' => '900000'])->assertOk();
    }

    public function test_a_failed_automatic_label_waits_for_approval_and_an_expired_one_can_be_reissued(): void
    {
        Storage::fake('local');
        $this->fakeBiteship(422);
        $this->file($this->received())->assertCreated();
        $refund = Refund::firstOrFail();
        $this->upload($refund)->assertCreated()->assertJsonPath('data.label_created', false);
        $this->assertSame('pending', $refund->returnShipment()->value('status'));
        $this->act($this->admin, $refund, 'return-label')->assertJsonValidationErrors(['refund']);

        // Resi yang terbit lalu kedaluwarsa sebelum diputuskan: Admin Toko menerbitkan yang baru, dan pembatalan ikut membatalkannya.
        $refund->returnShipment()->update(['status' => 'expired', 'issued_at' => now()->subDays(4), 'attempt' => 2]);
        Http::swap(new Factory);
        $this->fakeBiteship();
        $this->act($this->admin, $refund, 'return-label')->assertOk();
        $this->assertSame('RET-1', $refund->returnShipment()->value('waybill_id'));
        $this->act($this->cs, $refund, 'cancel', ['note' => 'Pelanggan menarik pengajuan'])->assertOk();
        $this->assertSame([Refund::CANCELLED, 'cancelled'], [$refund->fresh()->status, $refund->returnShipment()->value('status')]);
    }
}
