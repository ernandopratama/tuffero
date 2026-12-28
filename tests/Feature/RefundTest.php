<?php

namespace Tests\Feature;

use App\Mail\CustomerServiceMessage;
use App\Models\AuditLog;
use App\Models\CustomerEmail;
use App\Models\FollowUp;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\Refund;
use App\Models\ReplyTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\RefundService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ReplyTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\OpensRefundForm;
use Tests\TestCase;

class RefundTest extends TestCase
{
    use OpensRefundForm, RefreshDatabase;

    private const EMAIL = 'budi@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 100]);
    }

    private function staff(string $role, array $attributes = []): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now(), ...$attributes]);
        $user->assignRole($role);

        return $user;
    }

    /** Pesanan yang sudah diterima pelanggan `$daysAgo` hari lalu. */
    private function received(int $quantity = 2, float $daysAgo = 1, string $status = Order::COMPLETED, array $extra = [], int $discount = 0): Order
    {
        $this->postJson('/api/v1/cart/items', ['sku' => 'NAS-01', 'quantity' => $quantity])->assertOk();

        foreach ($extra as $sku => $qty) {
            $this->postJson('/api/v1/cart/items', ['sku' => $sku, 'quantity' => $qty])->assertOk();
        }

        $ref = $this->withHeader('Idempotency-Key', 'key-'.str()->random(20))->postJson('/api/v1/checkout', [
            'customer_name' => 'Budi Uji',
            'customer_email' => self::EMAIL,
            'customer_phone' => '081234567890',
            'address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'courier' => 'jnt',
            'service' => 'ez',
        ])->assertCreated()->json('data.public_ref');

        $order = Order::where('public_ref', $ref)->firstOrFail();
        $order->forceFill(['status' => $status, 'payment_status' => 'paid', 'paid_at' => now()->subDays($daysAgo + 2), 'discount_total' => $discount])->save();
        $order->shipment()->create(['provider' => 'manual', 'courier_code' => 'jnt', 'service_code' => 'ez', 'waybill_id' => 'RESI'.$order->id, 'status' => 'delivered', 'shipping_fee' => 10000, 'shipped_at' => now()->subDays($daysAgo + 1), 'delivered_at' => now()->subDays($daysAgo)]);

        return $order->fresh();
    }

    /** @param array<string, mixed> $override */
    private function body(Order $order, array $override = []): array
    {
        return [
            'order_number' => $order->order_number,
            'contact' => self::EMAIL,
            'reason_type' => 'damaged',
            'customer_choice' => 'refund',
            'evidence_count' => 1,
            'description' => 'Kemasan penyok dan kue hancur saat tiba.',
            'contact_preference' => 'whatsapp',
            'items' => [['id' => 1, 'quantity' => 1]],
            'terms' => true,
            ...$override,
        ];
    }

    private function submit(Order $order, array $override = [], ?string $key = null)
    {
        $this->openForm($order);

        return $this->withHeader('Idempotency-Key', $key ?? 'rf-'.str()->random(16))->postJson('/api/v1/refunds', $this->body($order, $override));
    }

    private function filed(Order $order, array $override = []): Refund
    {
        $this->submit($order, $override)->assertCreated();

        return Refund::latest('id')->firstOrFail();
    }

    public function test_my_orders_shows_the_return_button_only_while_items_can_still_be_claimed(): void
    {
        $user = User::factory()->create();
        $own = fn (Order $order) => tap($order, fn (Order $o) => $o->forceFill(['user_id' => $user->id])->save());
        $order = $own($this->received(2));
        $late = $own($this->received(1, 8));
        $shipped = $own($this->received(1, 1, Order::SHIPPED));
        $state = fn (Order $o) => collect($this->actingAs($user)->getJson('/api/v1/account/orders')->assertOk()->json('data.items'))->firstWhere('order_number', $o->order_number);

        $this->assertSame(['open', self::EMAIL], [$state($order)['refund_state'], $state($order)['refund_contact']]);
        $this->assertSame(['closed', null], [$state($late)['refund_state'], $state($late)['refund_contact']]);
        $this->assertNull($state($shipped)['refund_state']);

        // Satu dari dua barang diajukan: masih bisa; keduanya diajukan: tombol mati.
        $this->filed($order);
        $this->assertSame('opened', $state($order)['refund_state']);
        $second = $this->filed($order);
        $this->assertSame(['claimed', null], [$state($order)['refund_state'], $state($order)['refund_contact']]);
        // Rincian pesanan memakai keadaan yang sama (D-250).
        $detail = fn (Order $o) => $this->actingAs($user)->getJson("/api/v1/orders/{$o->public_ref}")->assertOk()->json('data.refund_state');
        $this->assertSame(['claimed', 'closed', null], [$detail($order), $detail($late), $detail($shipped)]);

        // Pengajuan yang dibatalkan tidak dihitung, jadi barangnya bisa diajukan lagi.
        $this->act($this->staff('customer-service'), $second, 'cancel', ['note' => 'Pelanggan menarik pengajuan'])->assertOk();
        $this->assertSame('opened', $state($order)['refund_state']);
    }

    public function test_goods_that_must_come_back_are_checked_even_without_a_tuffero_label(): void
    {
        $cs = $this->staff('customer-service');
        $storeAdmin = $this->staff('store-admin');
        $order = $this->received(3);
        $approve = function (Refund $refund) use ($cs, $storeAdmin) {
            $this->act($cs, $refund, 'evidence', ['result' => 'received', 'channel' => 'website', 'note' => 'Lengkap'])->assertOk();
            $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 50000])->assertOk();
        };

        // Saklar resi mati: tidak ada resi Tuffero, jadi pelanggan mengirim sendiri dan Gudang memeriksanya (D-270).
        $exchange = $this->filed($order, ['reason_type' => 'wrong_item', 'customer_choice' => 'resend']);
        $this->assertTrue($exchange->goods_back_required);
        $approve($exchange);
        $this->assertTrue($this->actingAs($cs)->getJson("/api/v1/admin/refunds/{$exchange->public_ref}")->json('data.awaiting_goods'));
        $this->act($cs, $exchange, 'refunded', ['reference' => 'RESI-TUKAR'])->assertUnprocessable()->assertJsonValidationErrors('refund');
        $this->assertSame(Refund::APPROVED, $exchange->fresh()->status);
        $this->act($this->staff('warehouse'), $exchange, 'received', ['condition' => 'good'])->assertOk();
        $this->act($cs, $exchange, 'refunded', ['reference' => 'RESI-TUKAR'])->assertOk();
        $this->assertSame('resend', $exchange->fresh()->refund_method);

        // Barang kurang tidak dikirim balik: tanpa konfirmasi.
        $missing = $this->filed($order, ['reason_type' => 'missing_item', 'customer_choice' => 'resend']);
        $this->assertFalse($missing->goods_back_required);
        $approve($missing);
        $this->act($cs, $missing, 'refunded', ['reference' => 'RESI-KURANG'])->assertOk();

        // Klaim lama (sebelum D-246) tidak ikut terkunci.
        $old = $this->filed($order, ['reason_type' => 'damaged']);
        $old->forceFill(['goods_back_required' => false])->save();
        $approve($old);
        $this->act($cs, $old, 'refunded', ['reference' => 'TRF-LAMA'])->assertOk();
    }

    private function act(User $user, Refund $refund, string $action, array $body = [])
    {
        return $this->actingAs($user)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/{$action}", $body);
    }

    public function test_admin_refund_routes_use_public_ref_not_numeric_id(): void
    {
        $refund = $this->filed($this->received());
        $cs = $this->staff('customer-service');

        $this->actingAs($cs)->getJson("/api/v1/admin/refunds/{$refund->public_ref}")->assertOk()->assertJsonPath('data.id', $refund->public_ref);
        $this->getJson("/api/v1/admin/refunds/{$refund->id}")->assertNotFound();
        $this->actingAs($this->staff('marketing'))->getJson("/api/v1/admin/refunds/{$refund->public_ref}")->assertForbidden();
    }

    // ---------- pelanggan ----------

    public function test_the_refund_page_is_served_in_both_languages_and_links_the_terms(): void
    {
        $this->get('/ajukan-refund')->assertOk()->assertSee('Ajukan refund atau retur')->assertSee('7 hari setelah paket diterima')->assertDontSee('3 hari kalender')->assertSee('href="/kontak#syarat"', false)->assertSee('content="noindex, nofollow"', false);
        $this->get('/ajukan-refund?lang=en')->assertOk()->assertSee('Request a refund or return')->assertSee('within 7 days')->assertDontSee('3 calendar days');
        $this->get('/cek-pesanan')->assertOk()->assertSee('/ajukan-refund', false);
    }

    /** D-235: halaman pesanan selesai menautkan form refund; tautannya dibentuk getter `refundUrl` (hanya nomor pesanan). */
    public function test_completed_order_page_links_the_refund_form(): void
    {
        $order = $this->received();

        $this->get("/pesanan/{$order->public_ref}")->assertOk()->assertSee('Hubungi CS untuk Retur / Refund')->assertSee(':href="refundUrl"', false);
        $this->get("/pesanan/{$order->public_ref}?lang=en")->assertOk()->assertSee('Contact CS for a Return / Refund');
    }

    public function test_lookup_hides_whether_an_order_exists(): void
    {
        $order = $this->received();

        $wrongContact = $this->postJson('/api/v1/refunds/lookup', ['order_number' => $order->order_number, 'contact' => 'orang.lain@example.com']);
        $unknownOrder = $this->postJson('/api/v1/refunds/lookup', ['order_number' => 'TF0000-000000', 'contact' => self::EMAIL]);

        $wrongContact->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->assertSame($wrongContact->json('errors'), $unknownOrder->json('errors'));
        $this->assertSame($wrongContact->json('message'), $unknownOrder->json('message'));
    }

    public function test_only_failed_lookups_use_up_the_limit_per_order(): void
    {
        $order = $this->received();
        $lookup = fn (string $contact) => $this->postJson('/api/v1/refunds/lookup', ['order_number' => $order->order_number, 'contact' => $contact]);

        foreach (range(1, 4) as $n) {
            $lookup(self::EMAIL)->assertOk();
        }
        foreach (range(1, 5) as $n) {
            $lookup("tebak{$n}@example.com")->assertUnprocessable();
        }

        // Batas per IP (10 per menit) dilewati dulu, supaya yang diuji batas per nomor pesanan. Data yang benar pun ikut ditolak.
        $this->travel(2)->minutes();
        $lookup('tebak6@example.com')->assertTooManyRequests();
        $lookup(self::EMAIL)->assertTooManyRequests();

        $this->travel(14)->minutes();
        $lookup(self::EMAIL)->assertOk();
    }

    /** Berkas sungguhan, bukan UploadedFile::fake(): yang palsu menebak jenis dari nama, jadi pemeriksaan isi tidak teruji. */
    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'rf');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, null, null, true);
    }

    private function video(): UploadedFile
    {
        return $this->file('unboxing.mp4', "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41".str_repeat("\x00", 64));
    }

    private function upload(string $ref, UploadedFile $file)
    {
        return $this->post("/api/v1/refunds/{$ref}/evidence", ['file' => $file], ['Accept' => 'application/json']);
    }

    public function test_the_customer_uploads_evidence_that_only_refund_staff_can_open(): void
    {
        Storage::fake('local');
        $refund = $this->filed($this->received());

        $this->upload($refund->public_ref, UploadedFile::fake()->image('kue.jpg', 800, 600))->assertCreated();
        $this->upload($refund->public_ref, $this->video())->assertCreated()->assertJsonPath('data.count', 2);

        $files = $refund->fresh()->evidence_files;
        $this->assertSame(['image/webp', 'video/mp4'], array_column($files, 'mime'));
        Storage::disk('local')->assertExists(array_column($files, 'path'));

        $url = "/api/v1/admin/refunds/{$refund->public_ref}";
        $this->getJson("{$url}/evidence/0")->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson("{$url}/evidence/0")->assertForbidden();

        $this->actingAs($this->staff('customer-service'))->getJson($url)->assertOk()
            ->assertJsonPath('data.evidence_files.1', ['url' => "{$url}/evidence/1", 'video' => true])
            ->assertDontSee('refund-evidence');
        $this->get("{$url}/evidence/1", ['Range' => 'bytes=0-3'])->assertStatus(206)->assertHeader('Content-Type', 'video/mp4');
        $this->get("{$url}/evidence/2")->assertNotFound();

        app(RefundService::class)->forgetEvidence($refund->fresh());
        Storage::disk('local')->assertMissing(array_column($files, 'path'));
        $this->assertNull($refund->fresh()->evidence_files);
    }

    public function test_evidence_upload_needs_the_session_that_filed_the_refund(): void
    {
        Storage::fake('local');
        $refund = $this->filed($this->received());
        $this->flushSession();

        $this->upload($refund->public_ref, $this->video())->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_contact_channel_is_chosen_after_filing_by_the_same_session_only(): void
    {
        $order = $this->openForm($this->received());
        $body = array_diff_key($this->body($order), ['contact_preference' => 1]);
        $ref = $this->withHeader('Idempotency-Key', 'rf-tanpa-pilihan')->postJson('/api/v1/refunds', $body)->assertCreated()->json('data.public_ref');
        $refund = Refund::where('public_ref', $ref)->firstOrFail();
        $this->assertSame('whatsapp', $refund->contact_preference);

        $this->patchJson("/api/v1/refunds/{$ref}/contact", ['contact_preference' => 'sms'])->assertUnprocessable();
        $this->patchJson("/api/v1/refunds/{$ref}/contact", ['contact_preference' => 'email'])->assertOk();
        $this->assertSame('email', $refund->fresh()->contact_preference);

        $this->flushSession();
        $this->patchJson("/api/v1/refunds/{$ref}/contact", ['contact_preference' => 'whatsapp'])->assertNotFound();
        $this->assertSame('email', $refund->fresh()->contact_preference);
    }

    public function test_the_customer_can_open_their_own_evidence_through_a_short_lived_link(): void
    {
        Storage::fake('local');
        $order = $this->received();
        $refund = $this->filed($order);
        $this->upload($refund->public_ref, $this->video())->assertCreated();
        $url = "/api/v1/orders/{$order->public_ref}";

        $this->flushSession();
        $this->withSession(["order_view.{$order->public_ref}" => true])->getJson($url)->assertOk()->assertJsonPath('data.returns.0.detail', null);
        $this->flushSession();
        $this->postJson('/api/v1/orders/lookup', ['order_number' => $order->order_number, 'contact' => self::EMAIL])->assertOk()->assertJsonPath('data.section', null);
        $link = $this->getJson($url)->assertOk()->assertJsonPath('data.returns.0.detail.evidence.0.video', true)->json('data.returns.0.detail.evidence.0.url');

        $this->flushSession();
        $this->get($link)->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->get($link, ['Range' => 'bytes=0-9'])->assertStatus(206);
        $this->get(strtok($link, '?'))->assertForbidden();
        $this->get(str_replace("{$refund->public_ref}/0", "{$refund->public_ref}/1", $link))->assertForbidden();
        $this->travel(3)->hours();
        $this->get($link)->assertForbidden();
    }

    public function test_check_order_accepts_a_request_number_only_with_the_matching_contact(): void
    {
        $order = $this->received();
        $refund = $this->filed($order);
        $this->flushSession();

        $this->postJson('/api/v1/orders/lookup', ['order_number' => $refund->refund_number, 'contact' => 'orang@lain.test'])->assertNotFound();
        $this->postJson('/api/v1/orders/lookup', ['order_number' => 'RF0000-000000', 'contact' => self::EMAIL])->assertNotFound();
        $this->getJson("/api/v1/orders/{$order->public_ref}")->assertNotFound();
        $this->postJson('/api/v1/orders/lookup', ['order_number' => strtolower($refund->refund_number), 'contact' => self::EMAIL])->assertOk()
            ->assertJsonPath('data.public_ref', $order->public_ref)->assertJsonPath('data.section', 'retur');
        $this->getJson("/api/v1/orders/{$order->public_ref}")->assertOk();
    }

    public function test_the_order_page_shows_every_refund_without_internal_notes(): void
    {
        $order = $this->received(2);
        $refund = $this->filed($order);
        $url = "/api/v1/orders/{$order->public_ref}";

        $this->flushSession();
        $this->getJson($url)->assertJsonMissing(['refund_number' => $refund->refund_number]);

        $this->postJson('/api/v1/orders/lookup', ['order_number' => $order->order_number, 'contact' => self::EMAIL])->assertOk();
        $refund->forceFill(['status' => Refund::AWAITING_EVIDENCE])->save();
        $this->getJson($url)->assertJsonPath('data.returns.0.needs_evidence', false);
        $refund->forceFill(['evidence_status' => 'insufficient'])->save();
        $this->getJson($url)->assertJsonPath('data.returns.0.needs_evidence', true)
            ->assertJsonPath('data.returns.0.detail.amounts', ['approved' => false, 'goods' => 50000, 'shipping' => intdiv($order->shipping_fee, 2), 'return_fee' => 0, 'total' => 50000 + intdiv($order->shipping_fee, 2)]);
        $refund->forceFill(['status' => Refund::REJECTED, 'rejection_reason' => 'Catatan internal', 'evidence_note' => 'Catatan video'])->save();
        $response = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.returns.0.refund_number', $refund->refund_number)
            ->assertJsonPath('data.returns.0.refund_status', Refund::REJECTED)
            ->assertJsonPath('data.returns.0.has_shipment', false)
            ->assertJsonCount(1, 'data.returns.0.items')
            ->assertJsonPath('data.returns.0.detail.description', $refund->description)
            ->assertJsonPath('data.returns.0.detail.reason_type', $refund->reason_type)
            ->assertJsonPath('data.returns.0.detail.amounts', ['approved' => false, 'goods' => $refund->requested_amount]);
        $this->assertStringNotContainsString('Catatan', $response->getContent());

        $refund->forceFill(['status' => Refund::APPROVED, 'approved_amount' => 50000, 'shipping_amount' => 4000, 'return_fee' => 1000])->save();
        $this->getJson($url)->assertJsonPath('data.returns.0.detail.amounts', ['approved' => true, 'goods' => 50000, 'shipping' => 4000, 'return_fee' => 1000, 'total' => 53000]);

        // Dibuka lewat tautan pesan (D-272): status tetap ada, isi pengajuan tidak.
        $this->flushSession();
        $this->withSession(["order_view.{$order->public_ref}" => true])->getJson($url)->assertOk()
            ->assertJsonPath('data.returns.0.refund_status', Refund::APPROVED)
            ->assertJsonPath('data.returns.0.detail', null)
            ->assertDontSee($refund->description);
    }

    public function test_evidence_is_deleted_75_days_after_the_request_is_closed(): void
    {
        Storage::fake('local');
        $refund = $this->filed($this->received());
        $this->upload($refund->public_ref, $this->video())->assertCreated();

        $this->travel(RefundService::EVIDENCE_KEEP_DAYS + 1)->days();
        $this->assertSame(0, app(RefundService::class)->pruneEvidence(), 'Pengajuan yang belum selesai tidak disentuh.');

        $refund->refresh()->forceFill(['status' => Refund::REFUNDED])->save();
        $this->travel(RefundService::EVIDENCE_KEEP_DAYS - 1)->days();
        $this->assertSame(0, app(RefundService::class)->pruneEvidence());

        $this->travel(2)->days();
        $this->assertSame(1, app(RefundService::class)->pruneEvidence());
        $this->assertNull($refund->fresh()->evidence_files);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_evidence_rejects_other_files_too_many_files_and_closed_requests(): void
    {
        Storage::fake('local');
        $refund = $this->filed($this->received());

        // Isi berkas yang diperiksa, bukan namanya.
        $this->upload($refund->public_ref, $this->file('video.mp4', '<?php echo 1;'))->assertUnprocessable()->assertJsonValidationErrors(['file' => 'evidence_type']);

        foreach (range(1, RefundService::EVIDENCE_MAX_FILES) as $n) {
            $this->upload($refund->public_ref, $this->video())->assertCreated();
        }
        $this->upload($refund->public_ref, $this->video())->assertUnprocessable()->assertJsonValidationErrors(['file' => 'evidence_max']);
        $this->assertCount(RefundService::EVIDENCE_MAX_FILES, Storage::disk('local')->allFiles());

        $refund->forceFill(['status' => Refund::UNDER_REVIEW])->save();
        $this->upload($refund->public_ref, $this->video())->assertUnprocessable()->assertJsonValidationErrors(['file' => 'evidence_closed']);
        $this->assertCount(RefundService::EVIDENCE_MAX_FILES, Storage::disk('local')->allFiles());
    }

    public function test_lookup_returns_claimable_items_and_the_claim_window_for_the_owner(): void
    {
        $order = $this->received(3, 1);

        foreach ([self::EMAIL, '0812-3456-7890'] as $contact) {
            $data = $this->postJson('/api/v1/refunds/lookup', ['order_number' => strtolower($order->order_number), 'contact' => $contact])->assertOk()->json('data');

            $this->assertSame(3, $data['items'][0]['available']);
            $this->assertSame(50000, $data['items'][0]['unit_price']);
            $this->assertTrue($data['windows']['claim']['open']);
            $this->assertTrue($data['windows']['return']['open']);
            $this->assertSame(Refund::SEND_BACK_REASONS, $data['send_back_reasons']);
        }
    }

    public function test_an_order_not_yet_received_has_no_window(): void
    {
        $order = $this->received(1, 1, Order::SHIPPED);

        $this->assertNull($this->postJson('/api/v1/refunds/lookup', ['order_number' => $order->order_number, 'contact' => self::EMAIL])->assertOk()->json('data.windows'));
        $this->submit($order)->assertUnprocessable()->assertJsonValidationErrors(['order' => 'not_received']);
        $this->assertSame(0, Refund::count());
    }

    public function test_the_refund_value_is_what_the_customer_paid_after_their_share_of_the_voucher(): void
    {
        $second = Product::create(['name' => 'Pia', 'slug' => 'pia', 'is_published' => true]);
        $variant = $second->variants()->create(['sku' => 'PIA-01', 'name' => 'Standar', 'price' => 30000, 'weight_gram' => 300]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $variant->id, 'quantity' => 100]);

        // 2 x Rp50.000 dan 1 x Rp30.000 = Rp130.000, voucher Rp13.000: dibayar Rp117.000 untuk barang.
        $order = $this->received(2, 1, Order::COMPLETED, ['PIA-01' => 1], 13000);
        $lookup = $this->postJson('/api/v1/refunds/lookup', ['order_number' => $order->order_number, 'contact' => self::EMAIL])->assertOk()->json('data');
        $this->assertTrue($lookup['has_discount']);
        $this->assertSame([90000, 27000], collect($lookup['items'])->pluck('paid_total')->all());

        // Satu dari dua Nastar: separuh dari yang dibayar untuk barisnya (Rp90.000), bukan Rp50.000.
        $this->submit($order, ['items' => [['id' => 1, 'quantity' => 1]]])->assertCreated();
        $line = Refund::firstOrFail()->items()->firstOrFail();
        $this->assertSame([45000, 50000, 45000], [Refund::first()->requested_amount, $line->unit_price_snapshot, $line->line_amount]);

        // Sisa barang diklaim semua: total seluruh pengajuan tepat sama dengan yang dibayar untuk barang.
        $this->submit($order, ['items' => [['id' => 1, 'quantity' => 1], ['id' => 2, 'quantity' => 1]]])->assertCreated();
        $this->assertSame(45000 + 45000 + 27000, (int) Refund::sum('requested_amount'));
        $this->assertSame((int) $order->subtotal - 13000, (int) Refund::sum('requested_amount'));
    }

    public function test_cs_only_notes_are_hidden_from_other_roles_on_orders_and_refunds(): void
    {
        $order = $this->received(3);
        $refund = $this->filed($order);
        $cs = $this->staff('customer-service');
        $secondCs = $this->staff('customer-service');
        $store = $this->staff('store-admin');
        $owner = $this->staff('owner');

        foreach (["/api/v1/admin/orders/{$order->public_ref}/comments", "/api/v1/admin/refunds/{$refund->public_ref}/comments"] as $url) {
            $this->actingAs($cs)->postJson($url, ['body' => 'Pelanggan sensitif, hubungi lewat WA', 'visibility' => 'cs'])->assertCreated()->assertJsonPath('data.visibility', 'cs');
            $this->actingAs($owner)->postJson($url, ['body' => 'Catatan staf biasa'])->assertCreated()->assertJsonPath('data.visibility', 'staff');

            $this->actingAs($cs)->getJson($url)->assertOk()->assertJsonCount(2, 'data.comments')->assertJsonPath('data.can_cs', true);
            foreach ([$owner] as $other) {
                $seen = $this->actingAs($other)->getJson($url)->assertOk()->assertJsonCount(1, 'data.comments')->assertJsonPath('data.can_cs', false);
                $this->assertStringNotContainsString('sensitif', $seen->getContent());
            }

            $this->actingAs($owner)->postJson($url, ['body' => 'Coba tulis catatan CS', 'visibility' => 'cs'])->assertForbidden();
            $this->actingAs($cs)->postJson($url, ['body' => 'x', 'visibility' => 'rahasia'])->assertUnprocessable();
            $this->actingAs($cs)->postJson($url, ['body' => 'Tag bukan CS', 'visibility' => 'cs', 'mentions' => [$store->public_id]])->assertUnprocessable();
            $this->actingAs($cs)->postJson($url, ['body' => 'Tag rekan CS', 'visibility' => 'cs', 'mentions' => [$secondCs->public_id]])->assertCreated();
        }

        $this->assertSame(4, AuditLog::where('action', 'comment.cs_created')->count());
        $this->assertStringNotContainsString('sensitif', AuditLog::where('action', 'comment.cs_created')->get()->toJson());
        $this->actingAs($this->staff('marketing'))->getJson("/api/v1/admin/refunds/{$refund->public_ref}/comments")->assertForbidden();
    }

    public function test_reply_templates_are_managed_only_by_customer_service_and_super_admin(): void
    {
        $seeded = ReplyTemplate::count();
        $this->assertGreaterThan(0, $seeded);
        $this->seed(ReplyTemplateSeeder::class);
        $this->assertSame($seeded, ReplyTemplate::count(), 'seeder tidak menimpa atau menggandakan');

        foreach (['customer-service', 'super-admin'] as $role) {
            $this->actingAs($this->staff($role))->getJson('/api/v1/admin/reply-templates')->assertOk()->assertJsonCount($seeded, 'data.items');
        }
        foreach (['store-admin', 'owner', 'warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->getJson('/api/v1/admin/reply-templates')->assertForbidden();
            $this->actingAs($this->staff($role))->postJson('/api/v1/admin/reply-templates', ['title' => 'x', 'body' => 'y'])->assertForbidden();
        }

        $cs = $this->staff('customer-service');
        $id = $this->actingAs($cs)->postJson('/api/v1/admin/reply-templates', ['title' => 'Uji', 'body' => 'Halo {nama}', 'scope' => 'any'])->assertCreated()->json('data.id');
        $this->actingAs($cs)->patchJson("/api/v1/admin/reply-templates/{$id}", ['is_active' => false])->assertOk();
        $this->actingAs($cs)->postJson('/api/v1/admin/reply-templates', ['title' => 'x', 'body' => 'y', 'scope' => 'semua'])->assertUnprocessable();
        $this->actingAs($cs)->postJson('/api/v1/admin/reply-templates', ['title' => 'x', 'body' => str_repeat('a', 1001)])->assertUnprocessable();
        $this->actingAs($this->staff('customer-service', ['mfa_totp_confirmed_at' => null]))->postJson('/api/v1/admin/reply-templates', ['title' => 'x', 'body' => 'y'])->assertForbidden();

        $this->assertSame(1, AuditLog::where('action', 'reply_template.created')->count());
        $this->assertSame(1, AuditLog::where('action', 'reply_template.updated')->count());
        $this->assertFalse(ReplyTemplate::where('public_id', $id)->firstOrFail()->is_active);
    }

    public function test_reply_templates_fill_variables_from_server_data_and_match_the_context(): void
    {
        $order = $this->received(2);
        $refund = $this->filed($order);
        $cs = $this->staff('customer-service');
        ReplyTemplate::create(['title' => 'Salah ketik', 'body' => 'Halo {nama} {tidak_dikenal}', 'scope' => 'order', 'sort_order' => 99]);
        ReplyTemplate::where('title', 'Info status dan resi')->update(['is_active' => false]);

        $forOrder = collect($this->actingAs($cs)->getJson("/api/v1/admin/orders/{$order->public_ref}/reply-templates")->assertOk()->json('data.items'));
        $this->assertSame('Halo Budi Uji {tidak_dikenal}', $forOrder->firstWhere('title', 'Salah ketik')['text'], 'variabel tak dikenal tidak diganti');
        $this->assertNull($forOrder->firstWhere('title', 'Info status dan resi'), 'template nonaktif tidak muncul');
        $this->assertNull($forOrder->firstWhere('title', 'Minta video unboxing'), 'template refund tidak muncul di pesanan');

        $forRefund = collect($this->actingAs($cs)->getJson("/api/v1/admin/refunds/{$refund->public_ref}/reply-templates")->assertOk()->json('data.items'));
        $video = $forRefund->firstWhere('title', 'Minta video unboxing')['text'];
        $this->assertStringContainsString('Budi Uji', $video);
        $this->assertStringContainsString($refund->refund_number, $video);
        $this->assertStringContainsString($order->order_number, $video);
        $this->assertStringNotContainsString('{', $video);
        $this->assertNull($forRefund->firstWhere('title', 'Salah ketik'));

        // Isi tidak membawa email, HP, atau alamat pelanggan.
        $this->assertStringNotContainsString(self::EMAIL, $forRefund->toJson());
        $this->assertStringNotContainsString('081234567890', $forRefund->toJson());

        // D-251: Retur & Tukar memakai template retur, tanpa template yang meminta rekening.
        $return = $this->filed($order, ['customer_choice' => 'voucher']);
        $titles = collect($this->actingAs($cs)->getJson("/api/v1/admin/refunds/{$return->public_ref}/reply-templates")->assertOk()->json('data.items'))->pluck('title');
        $this->assertContains('Retur disetujui dengan voucher pengganti', $titles);
        $this->assertNotContains('Refund disetujui, minta data transfer', $titles);
        $this->assertNotContains('Retur ditolak', $forRefund->pluck('title'));

        $this->actingAs($this->staff('store-admin'))->getJson("/api/v1/admin/orders/{$order->public_ref}/reply-templates")->assertForbidden();
        $this->actingAs($this->staff('owner'))->getJson("/api/v1/admin/refunds/{$refund->public_ref}/reply-templates")->assertForbidden();
    }

    public function test_quick_search_finds_records_for_cs_without_leaking_contact_data(): void
    {
        $order = $this->received(2);
        $refund = $this->filed($order);
        $cs = $this->staff('customer-service');
        $search = fn (string $q) => $this->actingAs($cs)->getJson('/api/v1/admin/quick-search?q='.urlencode($q));

        foreach ([$order->order_number, 'budi uji', '081234567890', '6281234567890', 'RESI'.$order->id] as $term) {
            $groups = collect($search($term)->assertOk()->json('data.groups'))->keyBy('key');
            $this->assertSame($order->order_number, $groups['orders']['rows'][0]['title'], "cari: {$term}");
        }

        $groups = collect($search($refund->refund_number)->assertOk()->json('data.groups'))->keyBy('key');
        $this->assertSame($refund->refund_number, $groups['refunds']['rows'][0]['title']);

        $json = $search('budi')->assertOk()->getContent();
        $this->assertStringNotContainsString(self::EMAIL, $json);
        $this->assertStringNotContainsString('081234567890', $json);

        $this->assertSame([], $search('zzzzzz')->assertOk()->json('data.groups'));
        $search('ab')->assertUnprocessable();
        // Admin Toko memutuskan refund (D-239), jadi grup refund ikut.
        $groups = collect($this->actingAs($this->staff('store-admin'))->getJson('/api/v1/admin/quick-search?q='.urlencode($refund->refund_number))->assertOk()->json('data.groups'))->keyBy('key');
        $this->assertTrue($groups->has('refunds'));
        $this->actingAs($this->staff('owner'))->getJson('/api/v1/admin/quick-search?q=budi')->assertForbidden();
        $this->actingAs($this->staff('warehouse'))->getJson('/api/v1/admin/quick-search?q=budi')->assertForbidden();
    }

    public function test_follow_ups_are_cs_only_validated_and_shown_on_the_dashboard(): void
    {
        $order = $this->received(2);
        $refund = $this->filed($order);
        $cs = $this->staff('customer-service');
        $owner = $this->staff('owner');
        $tomorrow = now()->addDay()->toDateString();

        $this->actingAs($cs)->postJson("/api/v1/admin/orders/{$order->public_ref}/follow-ups", ['note' => 'Hubungi lagi soal paket', 'due_on' => $tomorrow])->assertCreated()->assertJsonPath('data.created_by', $cs->name);
        $this->actingAs($cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/follow-ups", ['note' => 'Tunggu video', 'due_on' => now()->toDateString()])->assertCreated();

        $this->actingAs($cs)->postJson("/api/v1/admin/orders/{$order->public_ref}/follow-ups", ['note' => 'x', 'due_on' => now()->subDay()->toDateString()])->assertUnprocessable();
        $this->actingAs($cs)->postJson("/api/v1/admin/orders/{$order->public_ref}/follow-ups", ['note' => 'x', 'due_on' => now()->addDays(120)->toDateString()])->assertUnprocessable();
        $this->actingAs($cs)->postJson("/api/v1/admin/orders/{$order->public_ref}/follow-ups", ['note' => str_repeat('a', 201), 'due_on' => $tomorrow])->assertUnprocessable();

        $this->actingAs($owner)->getJson("/api/v1/admin/orders/{$order->public_ref}/follow-ups")->assertForbidden();
        $this->actingAs($owner)->postJson("/api/v1/admin/orders/{$order->public_ref}/follow-ups", ['note' => 'x', 'due_on' => $tomorrow])->assertForbidden();
        $this->actingAs($this->staff('customer-service', ['mfa_totp_confirmed_at' => null]))->postJson("/api/v1/admin/orders/{$order->public_ref}/follow-ups", ['note' => 'x', 'due_on' => $tomorrow])->assertForbidden();

        $this->actingAs($cs)->getJson("/api/v1/admin/orders/{$order->public_ref}/follow-ups")->assertOk()->assertJsonCount(1, 'data.items');

        $list = fn () => collect($this->actingAs($cs)->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.lists'))->firstWhere('key', 'followup_due');
        $this->assertCount(2, $list()['rows']);
        $this->assertSame('Tunggu video', $list()['rows'][0]['title'], 'yang paling mendesak lebih dulu');
        $this->assertSame(['cari' => $refund->refund_number], $list()['rows'][0]['query']);
        $this->assertNull(collect($this->actingAs($owner)->getJson('/api/v1/admin/dashboard')->json('data.lists'))->firstWhere('key', 'followup_due'));

        $first = FollowUp::where('note', 'Tunggu video')->firstOrFail();
        $this->actingAs($cs)->postJson("/api/v1/admin/follow-ups/{$first->public_id}/done")->assertOk();
        $this->actingAs($cs)->postJson("/api/v1/admin/follow-ups/{$first->public_id}/done")->assertOk();
        $this->actingAs($owner)->postJson("/api/v1/admin/follow-ups/{$first->public_id}/done")->assertForbidden();

        $this->assertCount(1, $list()['rows']);
        $this->assertSame(1, AuditLog::where('action', 'follow_up.done')->count(), 'selesai dua kali tetap satu catatan audit');
        $this->assertSame(2, AuditLog::where('action', 'follow_up.created')->count());
    }

    public function test_store_hours_go_to_every_tuffero_role_and_service_stats_to_cs_only(): void
    {
        $cs = $this->staff('customer-service');
        $text = function (string $at) use ($cs) {
            $this->travelTo(Carbon::parse($at, 'Asia/Jakarta'));
            // Sesi lama melewati batas tidak aktif (D-205); pengguna nyata masuk lagi, jadi mulai sesi baru.
            $this->flushSession();

            return $this->actingAs($cs)->getJson('/api/v1/admin/store-hours')->assertOk()->json('data.store_hours');
        };

        $this->assertSame(['open' => true, 'text' => 'Toko buka, tutup pukul 16.00 WIB'], $text('2026-11-16 10:00')); // Senin
        $this->assertSame(['open' => false, 'text' => 'Toko tutup, buka hari ini pukul 09.00 WIB'], $text('2026-11-16 08:00'));
        $this->assertSame(['open' => false, 'text' => 'Toko tutup, buka besok pukul 09.00 WIB'], $text('2026-11-16 16:00'));
        $this->assertSame(['open' => false, 'text' => 'Toko tutup, buka Senin pukul 09.00 WIB'], $text('2026-11-14 17:00')); // Sabtu sore
        $this->assertSame(['open' => false, 'text' => 'Toko tutup, buka besok pukul 09.00 WIB'], $text('2026-11-15 12:00')); // Minggu

        $owner = $this->actingAs($this->staff('owner'));
        $this->assertNotNull($owner->getJson('/api/v1/admin/store-hours')->assertOk()->json('data.store_hours'));
        $this->assertSame([], $owner->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.service_stats'));
        $this->actingAs($this->staff('admin-akc'))->getJson('/api/v1/admin/store-hours')->assertForbidden();
    }

    public function test_dashboard_service_stats_summarise_the_last_30_days_without_customer_data(): void
    {
        $order = $this->received(2);
        $refund = $this->filed($order);
        $cs = $this->staff('customer-service');
        $tiles = fn () => collect($this->actingAs($cs)->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.service_stats'))->keyBy('key');

        $this->assertSame('-', $tiles()['refund_first']['value'], 'belum ada data');
        $this->assertSame('-', $tiles()['refund_on_time']['value']);

        $refund->forceFill(['created_at' => now()->subHours(5), 'contacted_at' => now()->subHours(3), 'status' => Refund::REFUNDED, 'refunded_at' => now(), 'due_at' => now()->addDay()])->save();

        $this->assertSame('1', $tiles()['refund_done']['value']);
        $this->assertSame('2,0 jam', $tiles()['refund_first']['value']);
        $this->assertSame('100%', $tiles()['refund_on_time']['value']);

        // Selesai lewat batas waktu dihitung terlambat; yang lebih lama dari 30 hari tidak ikut.
        $refund->forceFill(['due_at' => now()->subDay()])->save();
        $this->assertSame('0%', $tiles()['refund_on_time']['value']);
        $refund->forceFill(['refunded_at' => now()->subDays(31)])->save();
        $this->assertSame('0', $tiles()['refund_done']['value']);

        $json = json_encode($tiles()->all());
        $this->assertStringNotContainsString('Budi', $json);
        $this->assertStringNotContainsString(self::EMAIL, $json);
        $this->assertStringNotContainsString('rupiah', $json);
    }

    public function test_cs_sends_email_only_on_demand_to_the_server_side_address_and_it_is_logged(): void
    {
        Mail::fake();
        $order = $this->received(2);
        $refund = $this->filed($order);
        $cs = $this->staff('customer-service');
        $url = "/api/v1/admin/orders/{$order->public_ref}/customer-emails";

        // Membuka riwayat tidak mengirim apa pun; alamat disamarkan.
        $this->actingAs($cs)->getJson($url)->assertOk()->assertJsonPath('data.to', 'b***@example.com');
        Mail::assertNothingSent();

        // Alamat tujuan dari server: kiriman `to` dari browser diabaikan.
        $this->actingAs($cs)->postJson($url, ['subject' => 'Info pesanan', 'text' => "Halo Budi,\nPesanan Anda <b>diproses</b>.", 'to' => 'penyerang@evil.test'])->assertCreated()->assertJsonPath('data.to', 'b***@example.com');
        Mail::assertSent(CustomerServiceMessage::class, function (CustomerServiceMessage $mail) {
            return $mail->hasTo(self::EMAIL) && ! $mail->hasTo('penyerang@evil.test') && str_contains($mail->body, 'Tim Customer Service Tuffero')
                && $mail->hasReplyTo(Setting::where('key', 'contact.admin_email')->value('value'));
        });
        Mail::assertSentCount(1);
        $this->assertStringNotContainsString('<b>', (new CustomerServiceMessage('s', 'x <b>y</b>'))->render(), 'HTML dari pengguna di-escape');

        // Jejak: subjek dan alamat tersamar, tanpa isi email.
        $this->assertSame(1, CustomerEmail::where('status', 'sent')->count());
        $this->assertSame(['Info pesanan'], CustomerEmail::pluck('subject')->all());
        $audit = AuditLog::where('action', 'customer_email.sent')->firstOrFail();
        $this->assertStringNotContainsString('Halo Budi', $audit->toJson());
        $this->assertStringNotContainsString(self::EMAIL, $audit->toJson());

        // Klik ganda, header injection, kosong, dan terlalu panjang ditolak.
        $this->actingAs($cs)->postJson($url, ['subject' => 'Info pesanan', 'text' => 'lagi'])->assertStatus(429);
        $this->actingAs($cs)->postJson($url, ['subject' => "Halo\r\nBcc: x@evil.test", 'text' => 'x'])->assertUnprocessable();
        $this->actingAs($cs)->postJson($url, ['subject' => '', 'text' => 'x'])->assertUnprocessable();
        $this->actingAs($cs)->postJson($url, ['subject' => 'ok', 'text' => str_repeat('a', 2001)])->assertUnprocessable();
        Mail::assertSentCount(1);

        // Refund memakai email pengaju; peran lain, tanpa MFA, atau tanpa izin lihat datanya ditolak.
        $this->actingAs($cs)->postJson("/api/v1/admin/refunds/{$refund->public_ref}/customer-emails", ['subject' => 'Refund', 'text' => 'x'])->assertCreated();
        Mail::assertSentCount(2);
        foreach (['owner', 'store-admin', 'warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->postJson($url, ['subject' => 'x', 'text' => 'y'])->assertForbidden();
            $this->actingAs($this->staff($role))->getJson($url)->assertForbidden();
        }
        $this->actingAs($this->staff('customer-service', ['mfa_totp_confirmed_at' => null]))->postJson($url, ['subject' => 'baru', 'text' => 'x'])->assertForbidden();
        Mail::assertSentCount(2);
    }

    public function test_a_failed_email_is_recorded_as_failed_and_reported_without_leaking_the_address(): void
    {
        $order = $this->received(2);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 2]);

        $response = $this->actingAs($this->staff('customer-service'))->postJson("/api/v1/admin/orders/{$order->public_ref}/customer-emails", ['subject' => 'Info', 'text' => 'Halo'])->assertStatus(502);

        $this->assertStringNotContainsString(self::EMAIL, $response->getContent());
        $this->assertSame(['failed'], CustomerEmail::pluck('status')->all());
        $this->assertSame(1, AuditLog::where('action', 'customer_email.failed')->count());
    }

    public function test_customer_history_links_orders_refunds_by_the_same_contact_without_leaking_it(): void
    {
        $first = $this->received(2);
        $second = $this->received(1);
        $refund = $this->filed($first);
        $cs = $this->staff('customer-service');

        $groups = collect($this->actingAs($cs)->getJson("/api/v1/admin/orders/{$second->public_ref}/customer-history")->assertOk()->json('data.groups'))->keyBy('key');
        $this->assertSame([$first->order_number], array_column($groups['orders']['rows'], 'title'), 'pesanan lain dengan kontak sama, bukan pesanan ini');
        $this->assertSame([$refund->refund_number], array_column($groups['refunds']['rows'], 'title'));
        // Label dan format tanggal diatur admin (Bahasa Indonesia), jadi server mengirim nilai mentah.
        $this->assertSame($first->created_at->toJSON(), $groups['orders']['rows'][0]['created_at']);
        $this->assertSame([$first->order_number, null], [$groups['refunds']['rows'][0]['subtitle'], $groups['refunds']['rows'][0]['method']]);

        $fromRefund = collect($this->actingAs($cs)->getJson("/api/v1/admin/refunds/{$refund->public_ref}/customer-history")->assertOk()->json('data.groups'))->keyBy('key');
        $this->assertCount(1, $fromRefund['orders']['rows'], 'pesanan kedua muncul dari sisi refund');
        $this->assertSame([], $fromRefund['refunds']['rows'], 'refund ini sendiri tidak ikut');

        $json = $this->actingAs($cs)->getJson("/api/v1/admin/orders/{$second->public_ref}/customer-history")->getContent();
        $this->assertStringNotContainsString(self::EMAIL, $json);
        $this->assertStringNotContainsString('081234567890', $json);

        // Kontak lain tidak ikut.
        Order::where('id', $second->id)->update(['customer_email' => 'lain@example.com', 'customer_phone' => '089900000000']);
        $alone = collect($this->actingAs($cs)->getJson("/api/v1/admin/orders/{$second->public_ref}/customer-history")->json('data.groups'))->keyBy('key');
        $this->assertSame([], $alone['orders']['rows']);

        // D-204 dan D-239: Admin Toko ikut search.quick dan melihat refund.
        $store = collect($this->actingAs($this->staff('store-admin'))->getJson("/api/v1/admin/orders/{$second->public_ref}/customer-history")->assertOk()->json('data.groups'))->keyBy('key');
        $this->assertTrue($store->has('refunds'));

        foreach (['owner', 'warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->getJson("/api/v1/admin/orders/{$second->public_ref}/customer-history")->assertForbidden();
        }
    }

    public function test_dashboard_lists_problem_shipments_and_low_reviews_for_cs(): void
    {
        $order = $this->received(2);
        $cs = $this->staff('customer-service');
        $list = fn (string $key) => collect($this->actingAs($cs)->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.lists'))->firstWhere('key', $key);

        $this->assertSame([], $list('shipment_problems')['rows']);
        $this->assertSame([], $list('low_reviews')['rows']);

        $order->shipment->forceFill(['status' => 'returned'])->save();
        $row = $list('shipment_problems')['rows'][0];
        $this->assertStringContainsString($order->order_number, $row['title']);
        $this->assertSame('Paket dikembalikan', $row['chip']['text']);
        $this->assertSame(['cari' => $order->order_number], $row['query']);

        $order->shipment->forceFill(['status' => 'delivered'])->save();
        $this->assertSame([], $list('shipment_problems')['rows'], 'paket normal tidak ikut');

        $product = Product::firstOrFail();
        $item = $order->items->first();
        ProductReview::create(['product_id' => $product->id, 'order_item_id' => $item->id, 'author_name' => 'Budi', 'rating' => 1, 'body' => 'Kecewa', 'is_published' => true]);
        ProductReview::create(['product_id' => $product->id, 'order_item_id' => null, 'author_name' => 'Sari', 'rating' => 5, 'body' => 'Enak', 'is_published' => true]);

        $rows = $list('low_reviews')['rows'];
        $this->assertCount(1, $rows, 'hanya bintang 1 sampai 2');
        $this->assertSame('★ 1', $rows[0]['chip']['text']);
        $this->assertSame(['cari' => $order->order_number], $rows[0]['query']);
    }

    public function test_customer_service_dashboard_shows_the_refund_queue_without_money(): void
    {
        $cs = $this->staff('customer-service');
        $order = $this->received(3);
        $this->submit($order)->assertCreated();
        $refund = Refund::firstOrFail();

        $data = $this->actingAs($cs)->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

        $this->assertSame(1, collect($data['kpis'])->firstWhere('key', 'refund_pending')['value']);
        $queue = collect($data['lists'])->firstWhere('key', 'refund_queue');
        $this->assertSame($refund->refund_number, $queue['rows'][0]['title']);
        $this->assertSame('AdminRefunds', $queue['rows'][0]['to']);
        $this->assertStringNotContainsString('rupiah', json_encode($data));

        $owner = $this->actingAs($this->staff('owner'))->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');
        $this->assertNull(collect($owner['kpis'])->firstWhere('key', 'refund_pending'));
    }

    public function test_the_customer_files_a_refund_and_the_server_computes_the_amount(): void
    {
        $cs = $this->staff('customer-service');
        $order = $this->received(3);

        $response = $this->submit($order, ['items' => [['id' => 1, 'quantity' => 2]], 'requested_amount' => 1, 'amount' => 1])->assertCreated();

        $refund = Refund::firstOrFail();
        $this->assertMatchesRegularExpression('/^RF\d{4}-\d{6}$/', $refund->refund_number);
        $this->assertSame(100000, $refund->requested_amount, 'harga dan jumlah dari database, bukan browser');
        $this->assertSame(Refund::SUBMITTED, $refund->status);
        $this->assertSame(self::EMAIL, $refund->requester_email);
        $this->assertSame('awaiting', $refund->evidence_status);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $refund->due_at->timestamp, 5);
        $this->assertSame(1, $refund->items()->count());
        $this->assertSame(['submitted'], $refund->histories()->pluck('to_status')->all());

        $this->assertSame($refund->refund_number, $response->json('data.refund_number'));
        $this->assertStringContainsString($refund->refund_number, $response->json('data.contact_urls.chat'));
        $this->assertContains('refund_submitted', $cs->notifications->pluck('data.event')->all());
    }

    public function test_new_requests_reach_support_store_admin_owner_and_super_admin_with_the_right_wording(): void
    {
        $recipients = collect(['customer-service', 'store-admin', 'owner', 'super-admin'])->map(fn (string $role) => $this->staff($role));
        $warehouse = $this->staff('warehouse');

        $this->submit($this->received(1), ['customer_choice' => 'refund'])->assertCreated();
        $this->submit($this->received(1), ['reason_type' => 'damaged', 'customer_choice' => 'resend'])->assertCreated();

        $titles = Refund::orderBy('id')->get()->map(fn (Refund $refund) => 'Pengajuan '.($refund->customer_choice === 'refund' ? 'refund' : 'retur')." {$refund->refund_number} menunggu diproses")->all();
        $this->assertStringStartsWith('Pengajuan retur', $titles[1]);

        foreach ($recipients as $user) {
            $this->assertEqualsCanonicalizing($titles, $user->notifications->pluck('data.title')->all());
        }

        $this->assertCount(0, $warehouse->notifications);
    }

    public function test_claims_have_seven_days_and_intact_returns_three(): void
    {
        $intact = ['reason_type' => 'return_unopened', 'customer_choice' => 'refund'];
        $this->submit($this->received(1, 2), $intact)->assertCreated();
        $this->assertTrue(Refund::firstOrFail()->goods_back_required);
        $this->submit($this->received(1, 2), ['customer_choice' => 'voucher'] + $intact)->assertJsonValidationErrors(['customer_choice' => 'choice_required']);

        $fourDays = $this->received(1, 4);
        $this->submit($fourDays, $intact)->assertJsonValidationErrors(['order' => 'window_closed']);
        $this->submit($fourDays, ['reason_type' => 'damaged'])->assertCreated();

        $this->submit($this->received(1, 8), ['reason_type' => 'damaged'])->assertJsonValidationErrors(['order' => 'window_closed']);
        $windows = $this->postJson('/api/v1/refunds/lookup', ['order_number' => $fourDays->order_number, 'contact' => self::EMAIL])->json('data.windows');
        $this->assertSame([true, false], [$windows['claim']['open'], $windows['return']['open']]);
    }

    public function test_evidence_and_a_choice_that_fits_the_problem_are_required(): void
    {
        $order = $this->received(2);

        $this->submit($order, ['evidence_count' => 0])->assertUnprocessable()->assertJsonValidationErrors(['evidence_count' => 'evidence_required']);
        $this->submit($order, ['evidence_count' => null])->assertUnprocessable()->assertJsonValidationErrors(['evidence_count' => 'evidence_required']);
        $this->submit($order, ['customer_choice' => null])->assertUnprocessable()->assertJsonValidationErrors(['customer_choice' => 'choice_required']);
        // Voucher tidak ditawarkan untuk salah kirim dan barang kurang (D-246).
        $this->submit($order, ['reason_type' => 'wrong_item', 'customer_choice' => 'voucher'])->assertUnprocessable()->assertJsonValidationErrors(['customer_choice' => 'choice_required']);
        $this->assertSame(0, Refund::count());

        $this->submit($order, ['reason_type' => 'wrong_item', 'customer_choice' => 'resend'])->assertCreated();
        $this->assertSame('resend', Refund::latest('id')->firstOrFail()->customer_choice);
        $lookup = $this->postJson('/api/v1/refunds/lookup', ['order_number' => $order->order_number, 'contact' => self::EMAIL])->assertOk();
        $this->assertSame(['resend', 'refund'], $lookup->json('data.choices.wrong_item'));
        $this->assertSame(['damaged', 'not_fit_for_consumption'], $lookup->json('data.packing_reasons'));
    }

    public function test_quantity_cannot_exceed_the_order_across_active_refunds_and_frees_up_when_closed(): void
    {
        $order = $this->received(2);

        $first = $this->filed($order);
        $this->submit($order, ['items' => [['id' => 1, 'quantity' => 2]]])->assertUnprocessable()->assertJsonValidationErrors(['items' => 'quantity_exceeded']);
        $this->submit($order, ['items' => [['id' => 1, 'quantity' => 1]]])->assertCreated();
        $this->submit($order)->assertUnprocessable();

        $this->act($this->staff('store-admin'), $first, 'reject', ['reason' => 'Bukti kurang'])->assertOk();
        $this->submit($order)->assertCreated();

        $available = $this->postJson('/api/v1/refunds/lookup', ['order_number' => $order->order_number, 'contact' => self::EMAIL])->json('data.items.0.available');
        $this->assertSame(0, $available);
    }

    public function test_lookup_numbers_items_per_order_without_database_ids(): void
    {
        $this->received(1);
        $pia = Product::create(['name' => 'Pia', 'slug' => 'pia', 'is_published' => true])
            ->variants()->create(['sku' => 'PIA-01', 'name' => 'Standar', 'price' => 30000, 'weight_gram' => 300]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'product_variant_id' => $pia->id, 'quantity' => 10]);
        $order = $this->received(2, 1, Order::COMPLETED, ['PIA-01' => 1]);

        $items = $this->postJson('/api/v1/refunds/lookup', ['order_number' => $order->order_number, 'contact' => self::EMAIL])->assertOk()->json('data.items');

        $this->assertSame([1, 2], array_column($items, 'id'));
        $this->submit($order, ['items' => [['id' => 2, 'quantity' => 1]]])->assertCreated();
        $this->assertSame($order->items()->orderBy('id')->pluck('id')[1], Refund::firstOrFail()->items()->value('order_item_id'));
    }

    public function test_follow_up_can_only_be_completed_by_someone_who_may_see_its_target(): void
    {
        $refund = $this->filed($this->received());
        $followUp = $this->actingAs($this->staff('customer-service'))
            ->postJson("/api/v1/admin/refunds/{$refund->public_ref}/follow-ups", ['note' => 'Hubungi pembeli', 'due_on' => today()->toDateString()])
            ->assertCreated()->json('data.id');

        Role::findOrCreate('penanda-saja', 'web')->givePermissionTo('followups.manage');
        $this->actingAs($this->staff('penanda-saja'))->postJson("/api/v1/admin/follow-ups/{$followUp}/done")->assertForbidden();
        $this->actingAs($this->staff('customer-service'))->postJson("/api/v1/admin/follow-ups/{$followUp}/done")->assertOk();
    }

    public function test_items_must_belong_to_the_order_and_not_repeat(): void
    {
        $order = $this->received(2);
        $other = $this->received(1);
        $line = 1;

        // ID database item (milik pesanan lain) bukan nomor baris pesanan ini, jadi ditolak.
        $this->submit($order, ['items' => [['id' => $other->items->first()->id, 'quantity' => 1]]])->assertUnprocessable()->assertJsonValidationErrors(['items' => 'items_invalid']);
        $this->submit($order, ['items' => [['id' => $line, 'quantity' => 1], ['id' => $line, 'quantity' => 1]]])->assertUnprocessable()->assertJsonValidationErrors(['items' => 'items_invalid']);
        $this->submit($order, ['items' => []])->assertUnprocessable();
        $this->assertSame(0, Refund::count());
    }

    public function test_submitting_twice_with_the_same_key_files_one_refund(): void
    {
        $order = $this->received(2);

        $this->submit($order, [], 'kunci-sama-1234')->assertCreated();
        $this->submit($order, [], 'kunci-sama-1234')->assertOk();

        $this->assertSame(1, Refund::count());

        $other = $this->received(1);
        $this->submit($other, [], 'kunci-sama-1234')->assertUnprocessable()->assertJsonValidationErrors('order');
    }

    public function test_validation_and_ownership_are_enforced_on_submit(): void
    {
        $order = $this->received(2);

        // withHeader menempel pada instance uji, jadi kunci dikosongkan untuk menguji header yang hilang.
        $this->withHeader('Idempotency-Key', '')->postJson('/api/v1/refunds', $this->body($order))->assertUnprocessable();
        $this->submit($order, ['terms' => false])->assertUnprocessable()->assertJsonValidationErrors(['terms' => 'terms_required']);
        $this->submit($order, ['description' => 'pendek'])->assertUnprocessable()->assertJsonValidationErrors(['description' => 'description_short']);
        $this->submit($order, ['reason_type' => 'berubah_pikiran'])->assertUnprocessable()->assertJsonValidationErrors('reason_type');
        $this->submit($order, ['contact_preference' => 'sms'])->assertUnprocessable();
        $this->submit($order, ['contact' => 'orang.lain@example.com'])->assertUnprocessable()->assertJsonValidationErrors(['order' => 'not_found']);
        $this->assertSame(0, Refund::count());

        $this->submit($order, ['description' => '<b>Kue</b> hancur <script>x()</script>saat tiba'])->assertCreated();
        $this->assertSame('Kue hancur x()saat tiba', Refund::firstOrFail()->description);
    }

    // ---------- admin ----------

    public function test_the_full_flow_cs_contacts_checks_video_owner_approves_cs_records_the_transfer(): void
    {
        $cs = $this->staff('customer-service');
        $owner = $this->staff('owner');
        $storeAdmin = $this->staff('store-admin');
        $order = $this->received(2);
        $refund = $this->filed($order);

        $this->act($cs, $refund, 'contacted', ['note' => 'Sudah chat WhatsApp'])->assertOk();
        $this->assertSame(Refund::AWAITING_EVIDENCE, $refund->fresh()->status);

        $this->act($cs, $refund, 'evidence', ['result' => 'insufficient', 'channel' => 'whatsapp', 'note' => 'Resi tidak terlihat'])->assertOk();
        $this->assertSame([Refund::AWAITING_EVIDENCE, 'insufficient'], [$refund->fresh()->status, $refund->fresh()->evidence_status]);

        $this->act($cs, $refund, 'evidence', ['result' => 'received', 'channel' => 'whatsapp', 'note' => 'Video lengkap, resi terlihat'])->assertOk();
        $this->assertSame([Refund::UNDER_REVIEW, 'received'], [$refund->fresh()->status, $refund->fresh()->evidence_status]);
        $this->assertContains('refund_review', $storeAdmin->notifications->pluck('data.event')->all());

        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 45000, 'note' => 'Potong diskon voucher'])->assertOk();
        $refund->refresh();
        $this->assertSame([Refund::APPROVED, 45000, $storeAdmin->id], [$refund->status, $refund->approved_amount, $refund->decided_by_user_id]);
        $this->assertContains('refund_approved', $cs->fresh()->notifications->pluck('data.event')->all());

        $this->act($this->staff('warehouse'), $refund, 'received', ['condition' => 'good'])->assertOk();
        $this->act($cs, $refund, 'refunded', ['reference' => 'TRF-998877', 'note' => 'Transfer BCA'])->assertOk();
        $refund->refresh();
        $this->assertSame([Refund::REFUNDED, 'manual_transfer', 'TRF-998877', $cs->id], [$refund->status, $refund->refund_method, $refund->refund_reference, $refund->refunded_by_user_id]);
        $this->assertNotNull($refund->refunded_at);

        $this->assertSame(
            ['submitted', 'awaiting_evidence', 'awaiting_evidence', 'under_review', 'approved', 'approved', 'refunded'],
            $refund->histories()->orderBy('id')->pluck('to_status')->all(),
        );
        $this->assertSame(Order::COMPLETED, $order->fresh()->status, 'status pesanan tidak diubah oleh refund per barang');
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    private function review(Refund $refund): Refund
    {
        $this->act($this->staff('customer-service'), $refund, 'evidence', ['result' => 'received', 'channel' => 'whatsapp', 'note' => 'Video lengkap'])->assertOk();

        return $refund;
    }

    public function test_every_refund_returns_a_share_of_the_shipping_fee_that_never_exceeds_what_was_paid(): void
    {
        $admin = $this->staff('store-admin');
        $order = $this->received(3);
        $order->forceFill(['shipping_fee' => 10000])->save();
        $detail = fn (Refund $refund) => $this->actingAs($admin)->getJson("/api/v1/admin/refunds/{$refund->public_ref}")->assertOk()->json('data');

        // Satu dari tiga barang: sepertiga ongkir, dibulatkan ke bawah, apa pun jenis masalahnya (D-270).
        $first = $this->review($this->filed($order, ['reason_type' => 'damaged']));
        $this->assertSame([['goods' => 50000, 'shipping' => 3333, 'return_fee' => 0, 'total' => 53333], 53333], [$detail($first)['estimate'], $detail($first)['total_refund']]);
        $this->assertSame(53333, $this->getJson('/api/v1/admin/refunds?kind=refund')->assertOk()->json('data.items.0.total_refund'));
        $this->act($admin, $first, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->assertSame([3333, 53333], [$first->fresh()->shipping_amount, $detail($first)['total_refund']]);
        $this->assertSame(1, AuditLog::where('action', 'refund.approved')->where('auditable_id', $first->id)->count());

        // Nilai diturunkan: alasannya wajib dan bagian ongkir ikut turun.
        $second = $this->review($this->filed($order, ['reason_type' => 'missing_item']));
        $this->act($admin, $second, 'approve', ['approved_amount' => 25000])->assertJsonValidationErrors('note');
        $this->act($admin, $second, 'approve', ['approved_amount' => 25000, 'note' => 'Hanya sebagian yang kurang'])->assertOk();
        $this->assertSame(1666, $second->fresh()->shipping_amount);

        // Pengajuan lama yang sudah mengembalikan ongkir penuh menyisakan nol.
        $first->forceFill(['shipping_amount' => 10000])->save();
        $third = $this->review($this->filed($order, ['reason_type' => 'wrong_item']));
        $this->act($admin, $third, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->assertSame(0, $third->fresh()->shipping_amount);
    }

    /** Angka yang tampil saat nilai diketik harus sama dengan yang disimpan saat disetujui: penuh, diturunkan, dengan voucher, dan dibulatkan. */
    public function test_the_amounts_shown_before_approval_equal_what_is_stored(): void
    {
        $admin = $this->staff('store-admin');

        foreach ([[1, 0, 50000], [1, 0, 33333], [1, 7000, 43000], [3, 0, 50000], [3, 10000, 12345]] as [$quantity, $discount, $amount]) {
            $order = $this->received($quantity, discount: $discount);
            $order->forceFill(['shipping_fee' => 8100, 'total' => 50000 * $quantity - $discount + 8100])->save();
            $refund = $this->review($this->filed($order, ['reason_type' => 'missing_item']));
            $url = "/api/v1/admin/refunds/{$refund->public_ref}/amounts?approved_amount=";
            $shown = $this->actingAs($admin)->getJson($url.$amount)->assertOk()->json('data');

            $this->act($admin, $refund, 'approve', ['approved_amount' => $amount, 'note' => 'Sesuai bukti'])->assertOk();
            $refund->refresh();
            $this->assertSame([$refund->approved_amount, $refund->shipping_amount, $refund->return_fee, $refund->totalRefund()], array_values($shown));
            $this->assertLessThanOrEqual($order->total, $shown['total']);
            // Sudah diputuskan: tidak ada lagi perkiraan.
            $this->getJson($url.$amount)->assertUnprocessable();
        }
    }

    /** D-289: Admin Toko mengisi total dana; barang dan ongkir dibagi sebanding, dan centang ongkir bisa dilepas dengan alasan. */
    public function test_the_store_admin_approves_a_total_with_or_without_shipping(): void
    {
        $admin = $this->staff('store-admin');
        $approve = function (int $quantity, int $fee, array $body) use ($admin) {
            $order = $this->received($quantity);
            $order->forceFill(['shipping_fee' => $fee, 'total' => 50000 * $quantity + $fee])->save();
            $refund = $this->review($this->filed($order, ['reason_type' => 'missing_item']));
            $url = "/api/v1/admin/refunds/{$refund->public_ref}/amounts?".http_build_query($body);
            $shown = $this->actingAs($admin)->getJson($url)->assertOk()->json('data');

            // Kurang dari penuh tanpa alasan ditolak; penuh tidak butuh alasan.
            if ($body['total_amount'] < 50000 + intdiv($fee, $quantity)) {
                $this->act($admin, $refund, 'approve', $body)->assertJsonValidationErrors('note');
                $body['note'] = 'Sesuai bukti';
            }
            $this->act($admin, $refund, 'approve', $body)->assertOk();
            $refund->refresh();
            $this->assertSame([$refund->approved_amount, $refund->shipping_amount, 0, $refund->totalRefund()], array_values($shown));
            $this->assertSame($body['total_amount'], $refund->totalRefund());

            return [$refund->approved_amount, $refund->shipping_amount];
        };

        $this->assertSame([50000, 8100], $approve(1, 8100, ['total_amount' => 58100]));
        $this->assertSame([25000, 4050], $approve(1, 8100, ['total_amount' => 29050, 'include_shipping' => 1]));
        $this->assertSame([50000, 0], $approve(1, 8100, ['total_amount' => 50000, 'include_shipping' => 0]));
        $this->assertSame('Ongkir kirim tidak dikembalikan. Sesuai bukti', Refund::latest('id')->first()->histories()->latest('id')->value('reason'));
        $this->assertTrue(AuditLog::where('action', 'refund.approved')->latest('id')->first()->changes['shipping_withheld']);
        // Ongkir jauh lebih mahal dari barang: total ganjil tetap persis, ongkir tidak melebihi bagiannya.
        [$goods, $shipping] = $approve(1, 170000, ['total_amount' => 100001]);
        $this->assertLessThanOrEqual(intdiv(170000 * $goods, 50000), $shipping);
    }

    public function test_a_total_above_what_was_paid_is_refused(): void
    {
        $admin = $this->staff('store-admin');
        $order = $this->received(1);
        $order->forceFill(['shipping_fee' => 8100, 'total' => 58100])->save();
        $refund = $this->review($this->filed($order, ['reason_type' => 'missing_item']));

        foreach ([['total_amount' => 58101], ['total_amount' => 50001, 'include_shipping' => 0], ['total_amount' => 0], ['total_amount' => 50000, 'approved_amount' => 50000]] as $body) {
            $this->act($admin, $refund, 'approve', $body + ['note' => 'Alasan'])->assertJsonValidationErrors('total_amount');
        }
        $this->assertSame(Refund::UNDER_REVIEW, $refund->fresh()->status);
    }

    public function test_the_amounts_preview_is_limited_to_the_requested_value_and_the_deciding_role(): void
    {
        $refund = $this->review($this->filed($this->received(1)));
        $url = "/api/v1/admin/refunds/{$refund->public_ref}/amounts?approved_amount=";

        $this->actingAs($this->staff('customer-service'))->getJson($url.'50000')->assertForbidden();
        $this->actingAs($this->staff('store-admin'));
        foreach (['0', '50001', 'abc', ''] as $amount) {
            $this->getJson($url.$amount)->assertJsonValidationErrors('approved_amount');
        }
    }

    public function test_the_form_estimate_equals_what_approval_gives(): void
    {
        $admin = $this->staff('store-admin');
        // Voucher Rp20.000 dan ongkir bersubsidi: pembulatan ke bawah di nilai barang dan di bagian ongkir.
        $order = $this->received(3, discount: 20000);
        $order->forceFill(['shipping_fee' => 12000, 'shipping_discount' => 2000])->save();
        $this->openForm($order);
        $ask = fn (int $quantity) => $this->postJson('/api/v1/refunds/estimate', ['order_number' => $order->order_number, 'contact' => self::EMAIL, 'reason_type' => 'damaged', 'items' => [['id' => 1, 'quantity' => $quantity]]])->assertOk()->json('data');

        foreach ([1, 2] as $quantity) {
            $estimate = $ask($quantity);
            $refund = $this->review($this->filed($order, ['items' => [['id' => 1, 'quantity' => $quantity]]]));
            $this->act($admin, $refund, 'approve', ['approved_amount' => $refund->requested_amount])->assertOk();
            $refund->refresh();
            $this->assertSame([$refund->approved_amount, $refund->shipping_amount, $refund->totalRefund()], [$estimate['items'], $estimate['shipping'], $estimate['total']]);
            $this->assertGreaterThan(0, $estimate['shipping']);
            $this->assertNull($estimate['method']);
        }

        $this->assertSame(2, Refund::count());
    }

    public function test_the_estimate_is_only_for_the_owner_and_guessing_is_limited(): void
    {
        $order = $this->openForm($this->received());
        $body = ['order_number' => $order->order_number, 'contact' => self::EMAIL, 'reason_type' => 'damaged', 'items' => [['id' => 1, 'quantity' => 1]]];
        $ask = fn (array $override = []) => $this->postJson('/api/v1/refunds/estimate', $override + $body);

        // Pemilik boleh mengganti pilihan berkali-kali.
        foreach (range(1, 12) as $i) {
            $ask()->assertOk();
        }

        // Kontak orang lain dan pesanan yang tidak ada menjawab sama, tanpa nominal.
        $other = $ask(['contact' => 'orang.lain@example.com'])->assertUnprocessable()->assertJsonMissingPath('data.total');
        $this->assertSame($other->json(), $ask(['order_number' => 'TF0000-000000'])->assertUnprocessable()->json());
        $ask(['items' => [['id' => 99, 'quantity' => 1]]])->assertJsonValidationErrors(['items' => 'items_invalid']);
        $ask(['items' => [['id' => 1, 'quantity' => 9]]])->assertJsonValidationErrors(['items' => 'quantity_exceeded']);

        foreach (range(1, 2) as $i) {
            $ask(['contact' => 'orang.lain@example.com'])->assertUnprocessable();
        }

        $ask(['contact' => 'orang.lain@example.com'])->assertTooManyRequests();
    }

    public function test_the_estimate_refuses_a_closed_window(): void
    {
        $order = $this->openForm($this->received(daysAgo: 4));
        $body = ['order_number' => $order->order_number, 'contact' => self::EMAIL, 'items' => [['id' => 1, 'quantity' => 1]]];

        $this->postJson('/api/v1/refunds/estimate', $body + ['reason_type' => 'return_unopened'])->assertJsonValidationErrors(['order' => 'window_closed']);
        $this->postJson('/api/v1/refunds/estimate', $body + ['reason_type' => 'damaged'])->assertOk();
    }

    public function test_the_shipping_share_counts_only_what_the_customer_really_paid(): void
    {
        $admin = $this->staff('store-admin');
        $whole = ['reason_type' => 'missing_item', 'items' => [['id' => 1, 'quantity' => 2]]];
        $approve = function (Order $order, array $body) use ($admin) {
            $refund = $this->review($this->filed($order, $body));
            $this->act($admin, $refund, 'approve', ['approved_amount' => $refund->requested_amount])->assertOk();

            return $refund->fresh();
        };

        // Voucher Rp20.000 dan gratis ongkir Rp10.000: seluruh barang kembali = tepat yang dibayar.
        $order = $this->received(2, discount: 20000);
        $order->forceFill(['shipping_fee' => 12000, 'shipping_discount' => 10000])->save();
        $this->assertSame([80000, 2000, 82000], [($refund = $approve($order, $whole))->approved_amount, $refund->shipping_amount, $refund->totalRefund()]);

        $covered = $this->received(2);
        $covered->forceFill(['shipping_discount' => $covered->shipping_fee])->save();
        $this->assertSame(0, $approve($covered, $whole)->shipping_amount);

        // Kirim ulang bukan pengembalian dana.
        $this->assertSame(0, $approve($this->received(2), ['customer_choice' => 'resend'] + $whole)->shipping_amount);
    }

    public function test_cs_records_the_customer_choice_after_the_video_and_the_finish_follows_it(): void
    {
        $cs = $this->staff('customer-service');
        $owner = $this->staff('owner');
        $storeAdmin = $this->staff('store-admin');
        $order = $this->received(3);

        $refund = $this->filed($order, ['reason_type' => 'wrong_item']);
        $this->act($cs, $refund, 'choice', ['choice' => 'voucher'])->assertUnprocessable()->assertJsonValidationErrors('refund');

        $this->act($cs, $refund, 'evidence', ['result' => 'received', 'channel' => 'whatsapp', 'note' => 'Video lengkap'])->assertOk();
        $this->act($owner, $refund, 'choice', ['choice' => 'voucher'])->assertForbidden();
        $this->act($cs, $refund, 'choice', ['choice' => 'tunai'])->assertUnprocessable()->assertJsonValidationErrors('choice');
        $this->act($cs, $refund, 'choice', ['choice' => 'voucher', 'note' => 'Pelanggan pilih voucher'])->assertOk();

        $detail = fn () => $this->actingAs($owner)->getJson("/api/v1/admin/refunds/{$refund->public_ref}")->json('data');
        $this->assertSame(['voucher', 0], [$detail()['customer_choice'], $detail()['estimate']['shipping']], 'ongkir hanya untuk pengembalian dana');
        $this->assertStringContainsString('Pilihan pelanggan: voucher', $refund->histories()->latest('id')->value('reason'));

        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->act($this->staff('warehouse'), $refund, 'received', ['condition' => 'good'])->assertOk();
        $this->act($cs, $refund, 'refunded', ['reference' => 'VCR-ABC'])->assertOk();

        $refund->refresh();
        $this->assertSame([Refund::REFUNDED, 'voucher', 'VCR-ABC'], [$refund->status, $refund->refund_method, $refund->refund_reference]);
        $this->assertSame('voucher', collect($this->actingAs($cs)->getJson('/api/v1/admin/refunds')->json('data.items'))->firstWhere('id', $refund->public_ref)['refund_method']);

        // Kirim ulang memakai jalur yang sama; pengembalian dana tetap bawaan.
        $resend = $this->filed($order, ['reason_type' => 'damaged']);
        $this->act($cs, $resend, 'evidence', ['result' => 'received', 'channel' => 'email', 'note' => 'Lengkap'])->assertOk();
        $this->assertSame('refund', $resend->fresh()->customer_choice);
        $this->act($cs, $resend, 'choice', ['choice' => 'resend'])->assertOk();
        $this->act($storeAdmin, $resend, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->act($this->staff('warehouse'), $resend, 'received', ['condition' => 'good'])->assertOk();
        $this->act($cs, $resend, 'refunded', ['reference' => 'RESI-KIRIM-ULANG'])->assertOk();
        $this->assertSame('resend', $resend->fresh()->refund_method);

        $transfer = $this->filed($order, ['reason_type' => 'damaged']);
        $this->act($cs, $transfer, 'evidence', ['result' => 'received', 'channel' => 'email', 'note' => 'Lengkap'])->assertOk();
        $this->act($storeAdmin, $transfer, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->act($this->staff('warehouse'), $transfer, 'received', ['condition' => 'good'])->assertOk();
        $this->act($cs, $transfer, 'refunded', ['reference' => 'TRF-1'])->assertOk();
        $this->assertSame('manual_transfer', $transfer->fresh()->refund_method);
    }

    public function test_the_choice_locks_once_the_store_admin_decides_and_picks_the_menu(): void
    {
        $cs = $this->staff('customer-service');
        $storeAdmin = $this->staff('store-admin');
        $order = $this->received(2);
        $refund = $this->filed($order, ['reason_type' => 'missing_item']);
        $voucher = $this->filed($order, ['reason_type' => 'damaged']);

        $this->act($cs, $refund, 'evidence', ['result' => 'received', 'channel' => 'email', 'note' => 'Lengkap'])->assertOk();
        $this->act($cs, $voucher, 'evidence', ['result' => 'received', 'channel' => 'email', 'note' => 'Lengkap'])->assertOk();
        $this->act($cs, $voucher, 'choice', ['choice' => 'voucher'])->assertOk();

        // Menu Refund hanya dana kembali; menu Retur & Tukar hanya kirim ulang, tukar, dan voucher. Angka tab mengikuti menunya.
        $list = fn (string $kind) => $this->actingAs($cs)->getJson("/api/v1/admin/refunds?kind={$kind}");
        $this->assertSame([$refund->public_ref], collect($list('refund')->json('data.items'))->pluck('id')->all());
        $this->assertSame([$voucher->public_ref], collect($list('replacement')->json('data.items'))->pluck('id')->all());
        $this->assertSame(['under_review' => 1], $list('replacement')->json('data.meta.counts'));
        $this->assertCount(2, $this->actingAs($cs)->getJson('/api/v1/admin/refunds')->json('data.items'));

        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->act($cs, $refund, 'choice', ['choice' => 'voucher'])->assertUnprocessable()->assertJsonValidationErrors('refund');
        $this->assertSame('refund', $refund->fresh()->customer_choice);

        // D-251: kabar ke CS menyebut apa yang diberikan; tanpa rekening dan transfer untuk Retur & Tukar.
        $titles = fn () => json_encode($cs->notifications()->pluck('data')->all(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('dana menunggu dikembalikan', $titles());
        $this->act($storeAdmin, $voucher, 'approve', ['approved_amount' => 40000, 'note' => 'Sebagian masih utuh'])->assertOk();
        $this->assertStringContainsString("Pengajuan {$voucher->refund_number} disetujui, barang harus dikirim balik", $titles());
        $this->act($this->staff('warehouse'), $voucher, 'received', ['condition' => 'good'])->assertOk();
        $this->assertStringContainsString("Barang retur {$voucher->refund_number} sudah diperiksa, voucher siap diberikan", $titles());
    }

    public function test_permissions_follow_the_role_matrix(): void
    {
        $refund = $this->filed($this->received(2));

        $this->getJson('/api/v1/admin/refunds')->assertUnauthorized();

        foreach (['warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->getJson('/api/v1/admin/refunds')->assertForbidden();
            $this->act($this->staff($role), $refund, 'contacted')->assertForbidden();
        }

        $owner = $this->staff('owner');
        $this->actingAs($owner)->getJson('/api/v1/admin/refunds')->assertOk();
        foreach (['contacted', 'evidence', 'refunded', 'cancel', 'approve', 'reject'] as $action) {
            $this->act($owner, $refund, $action, ['note' => 'x', 'result' => 'received', 'channel' => 'whatsapp', 'reference' => 'x'])->assertForbidden();
        }

        // Admin Toko memutuskan (D-239), tetapi tidak mencatat video atau transfer: pemutus dan pembayar tetap orang berbeda.
        $storeAdmin = $this->staff('store-admin');
        $this->actingAs($storeAdmin)->getJson('/api/v1/admin/refunds')->assertOk();
        foreach (['contacted', 'evidence', 'refunded', 'cancel'] as $action) {
            $this->act($storeAdmin, $refund, $action, ['note' => 'x'])->assertForbidden();
        }

        $cs = $this->staff('customer-service');
        $this->actingAs($cs)->getJson('/api/v1/admin/refunds')->assertOk();
        foreach (['approve', 'reject'] as $action) {
            $this->act($cs, $refund, $action, ['approved_amount' => 1, 'reason' => 'x'])->assertForbidden();
        }

        $this->act($this->staff('customer-service', ['mfa_totp_confirmed_at' => null]), $refund, 'contacted')->assertForbidden();
        $this->assertSame(Refund::SUBMITTED, $refund->fresh()->status);
    }

    public function test_invalid_transitions_and_amounts_are_refused(): void
    {
        $cs = $this->staff('customer-service');
        $owner = $this->staff('owner');
        $storeAdmin = $this->staff('store-admin');
        $refund = $this->filed($this->received(2), ['reason_type' => 'missing_item']);

        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 10000])->assertUnprocessable();
        $this->act($cs, $refund, 'refunded', ['reference' => 'X'])->assertUnprocessable();

        $this->act($cs, $refund, 'evidence', ['result' => 'received', 'channel' => 'email', 'note' => 'Video lengkap'])->assertOk();
        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 50001])->assertUnprocessable()->assertJsonValidationErrors('approved_amount');
        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 0])->assertUnprocessable();
        $this->act($cs, $refund, 'contacted')->assertUnprocessable();
        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 50000])->assertUnprocessable();
        $this->act($storeAdmin, $refund, 'reject', ['reason' => 'Terlambat'])->assertUnprocessable();
        $this->act($cs, $refund, 'refunded', [])->assertUnprocessable()->assertJsonValidationErrors('reference');
    }

    public function test_approval_needs_a_complete_video(): void
    {
        $owner = $this->staff('owner');
        $storeAdmin = $this->staff('store-admin');
        $refund = $this->filed($this->received(2));
        $refund->forceFill(['status' => Refund::UNDER_REVIEW])->save();

        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 10000])->assertUnprocessable()->assertJsonValidationErrors('refund');
    }

    public function test_reject_and_cancel_need_a_reason_and_only_work_before_a_decision(): void
    {
        $owner = $this->staff('owner');
        $storeAdmin = $this->staff('store-admin');
        $cs = $this->staff('customer-service');
        $order = $this->received(2);

        $toReject = $this->filed($order);
        $this->act($storeAdmin, $toReject, 'reject', [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->act($storeAdmin, $toReject, 'reject', ['reason' => 'Video menunjukkan kemasan utuh'])->assertOk();
        $this->assertSame([Refund::REJECTED, 'Video menunjukkan kemasan utuh'], [$toReject->fresh()->status, $toReject->fresh()->rejection_reason]);
        $this->act($cs, $toReject, 'cancel', ['note' => 'x'])->assertUnprocessable();

        $toCancel = $this->filed($order);
        $this->act($cs, $toCancel, 'cancel', [])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->act($cs, $toCancel, 'cancel', ['note' => 'Pelanggan menarik pengajuan'])->assertOk();
        $this->assertSame(Refund::CANCELLED, $toCancel->fresh()->status);
    }

    public function test_list_search_filter_and_counts(): void
    {
        $cs = $this->staff('customer-service');
        $a = $this->filed($this->received(2));
        $b = $this->filed($this->received(2));
        $this->act($cs, $b, 'contacted')->assertOk();

        $list = fn (string $query = '') => $this->actingAs($cs)->getJson('/api/v1/admin/refunds'.$query)->assertOk()->json('data');

        $this->assertSame(2, $list()['meta']['total']);
        $this->assertEquals(['submitted' => 1, 'awaiting_evidence' => 1], $list()['meta']['counts']);
        $this->assertSame([$b->refund_number], array_column($list('?status=awaiting_evidence')['items'], 'refund_number'));
        $this->assertSame([$a->refund_number], array_column($list('?search='.$a->refund_number)['items'], 'refund_number'));
        $this->assertSame(2, count($list('?search=Budi')['items']));

        $json = json_encode($list());
        $this->assertStringNotContainsString(self::EMAIL, $json);
        $this->assertStringNotContainsString('081234567890', $json);
    }

    public function test_detail_shows_items_contact_and_the_timeline(): void
    {
        $cs = $this->staff('customer-service');
        $refund = $this->filed($this->received(2), ['contact_preference' => 'email']);
        $this->act($cs, $refund, 'contacted', ['note' => 'Sudah dihubungi'])->assertOk();

        $data = $this->actingAs($cs)->getJson("/api/v1/admin/refunds/{$refund->public_ref}")->assertOk()->json('data');

        $this->assertSame(self::EMAIL, $data['requester_email']);
        $this->assertSame('email', $data['contact_preference']);
        $this->assertSame('Nastar', $data['items'][0]['name']);
        $this->assertSame(50000, $data['items'][0]['line_amount']);
        $this->assertSame(['submitted', 'awaiting_evidence'], array_column($data['history'], 'to'));
        $this->assertSame('Sudah dihubungi', $data['history'][1]['reason']);
        $this->assertArrayNotHasKey('ip_address', $data);
        $this->assertArrayNotHasKey('idempotency_key', $data);
    }

    public function test_dashboard_attention_follows_each_role(): void
    {
        $cs = $this->staff('customer-service');
        $owner = $this->staff('owner');
        $storeAdmin = $this->staff('store-admin');
        $refund = $this->filed($this->received(2));
        $attention = fn (User $user) => collect($this->actingAs($user)->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.attention'))->keyBy('key');

        $this->assertSame(1, $attention($cs)['refund_process']['count']);
        $this->assertArrayNotHasKey('refund_decide', $attention($cs)->all());
        $this->assertArrayNotHasKey('refund_process', $attention($owner)->all());

        $this->act($cs, $refund, 'evidence', ['result' => 'received', 'channel' => 'whatsapp', 'note' => 'Lengkap'])->assertOk();
        $this->assertSame(1, $attention($storeAdmin)['refund_decide']['count']);
        $this->assertArrayNotHasKey('refund_decide', $attention($owner)->all());
        $this->assertArrayNotHasKey('refund_process', $attention($cs)->all());

        $this->act($storeAdmin, $refund, 'approve', ['approved_amount' => 50000])->assertOk();
        $this->assertArrayNotHasKey('refund_payout', $attention($cs)->all(), 'barang belum diterima');
        $this->act($this->staff('warehouse'), $refund, 'received', ['condition' => 'good'])->assertOk();
        $this->assertSame(1, $attention($cs)['refund_payout']['count']);

        $refund->forceFill(['due_at' => now()->subDay()])->save();
        $this->assertSame(1, $attention($owner)['refund_overdue']['count']);
        $this->assertSame('bad', $attention($owner)['refund_overdue']['tone']);
    }
}
