<?php

namespace Tests\Feature;

use App\Mail\CustomerOrderUpdate;
use App\Models\AuditLog;
use App\Models\CustomerNotification;
use App\Models\InventoryStock;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\PrivacyRequest;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ProductReviewPhoto;
use App\Models\Refund;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PrivacyService;
use App\Services\StoreCatalogService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProductReviewTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $this->product = Product::create(['name' => 'Nastar', 'slug' => 'nastar', 'is_published' => true]);
        $variant = $this->product->variants()->create(['sku' => 'NAS-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500, 'is_active' => true]);
        InventoryStock::create(['warehouse_id' => Warehouse::where('code', 'MLG')->firstOrFail()->id, 'product_variant_id' => $variant->id, 'quantity' => 50]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function order(?User $user = null): Order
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

        return Order::where('public_ref', $ref)->firstOrFail();
    }

    private function review(Order $order, array $body = []): TestResponse
    {
        return $this->withSession(["order_access.{$order->public_ref}" => true])
            ->postJson("/api/v1/orders/{$order->public_ref}/reviews", ['sku' => 'NAS-01', 'rating' => 5, 'body' => 'Enak sekali.', ...$body]);
    }

    public function test_buyer_reviews_a_completed_order_once_with_a_shortened_name(): void
    {
        $order = $this->order();
        $order->forceFill(['status' => Order::COMPLETED])->save();

        $this->review($order)->assertCreated();
        $this->review($order)->assertUnprocessable();

        $this->assertSame(1, ProductReview::count());
        $this->assertSame('Budi U.', ProductReview::first()->author_name);
        $this->assertSame($this->product->id, ProductReview::first()->product_id);

        $this->withSession(["order_access.{$order->public_ref}" => true])->getJson("/api/v1/orders/{$order->public_ref}")
            ->assertJsonPath('data.items.0.can_review', false)
            ->assertJsonPath('data.items.0.review.rating', 5);
    }

    public function test_review_is_refused_before_completion_and_without_order_access(): void
    {
        $order = $this->order();

        $this->review($order)->assertUnprocessable();

        $order->forceFill(['status' => Order::COMPLETED])->save();
        $this->flushSession();
        $this->postJson("/api/v1/orders/{$order->public_ref}/reviews", ['sku' => 'NAS-01', 'rating' => 5])->assertNotFound();
        $this->assertSame(0, ProductReview::count());
    }

    public function test_review_validation_and_unknown_sku(): void
    {
        $order = $this->order();
        $order->forceFill(['status' => Order::COMPLETED])->save();

        $this->review($order, ['rating' => 6])->assertUnprocessable();
        $this->review($order, ['rating' => 0])->assertUnprocessable();
        $this->review($order, ['body' => str_repeat('x', 1001)])->assertUnprocessable();
        $this->review($order, ['sku' => 'TIDAK-ADA'])->assertUnprocessable();
        $this->assertSame(0, ProductReview::count());
    }

    public function test_published_reviews_show_on_the_product_page_and_hidden_ones_do_not(): void
    {
        ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'Sari P.', 'rating' => 4, 'body' => 'Renyah', 'is_published' => true]);
        ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'Rahasia R.', 'rating' => 1, 'body' => 'Disembunyikan', 'is_published' => false]);

        $this->get('/produk/nas-01')->assertOk()->assertSee('Sari P.')->assertSee('Renyah')->assertDontSee('Rahasia R.');
    }

    public function test_only_super_admin_can_manage_but_every_role_can_view(): void
    {
        $review = ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'Sari P.', 'rating' => 4]);
        $body = ['product_id' => $this->product->public_id, 'author_name' => 'Tamu', 'rating' => 5, 'body' => 'Bagus'];

        foreach (['owner', 'store-admin', 'customer-service', 'warehouse', 'marketing', 'super-admin'] as $role) {
            $this->actingAs($this->staff($role))->getJson('/api/v1/admin/product-reviews')->assertOk()->assertJsonPath('data.meta.total', 1);
        }

        foreach (['owner', 'store-admin', 'customer-service', 'warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role));
            $this->postJson('/api/v1/admin/product-reviews', $body)->assertForbidden();
            $this->patchJson("/api/v1/admin/product-reviews/{$review->public_id}", ['author_name' => 'X', 'rating' => 1])->assertForbidden();
            $this->deleteJson("/api/v1/admin/product-reviews/{$review->public_id}")->assertForbidden();
        }

        $this->assertSame(1, ProductReview::count());
        $this->assertSame(4, $review->fresh()->rating);
    }

    public function test_super_admin_creates_updates_hides_and_deletes_with_audit(): void
    {
        $this->actingAs($this->staff('super-admin'));
        $id = $this->postJson('/api/v1/admin/product-reviews', ['product_id' => $this->product->public_id, 'author_name' => 'Tamu', 'rating' => 5, 'body' => 'Bagus'])->assertCreated()->json('data.id');

        $this->patchJson("/api/v1/admin/product-reviews/{$id}", ['author_name' => 'Tamu', 'rating' => 3, 'is_published' => false])->assertOk()->assertJsonPath('data.rating', 3);
        $this->patchJson("/api/v1/admin/product-reviews/{$id}", ['product_id' => 999, 'author_name' => 'Tamu', 'rating' => 3])->assertUnprocessable();
        $this->postJson('/api/v1/admin/product-reviews', ['product_id' => $this->product->public_id, 'author_name' => 'Tamu', 'rating' => 9])->assertUnprocessable();

        $this->deleteJson("/api/v1/admin/product-reviews/{$id}")->assertOk();
        $this->assertDatabaseMissing('product_reviews', ['id' => $id]);
        $this->assertEqualsCanonicalizing(['product_review.created', 'product_review.updated', 'product_review.deleted'], AuditLog::pluck('action')->filter(fn ($a) => str_starts_with($a, 'product_review.'))->all());
    }

    public function test_guests_cannot_open_the_admin_list(): void
    {
        $this->getJson('/api/v1/admin/product-reviews')->assertUnauthorized();
    }

    // ---------- Foto, Penilaian Saya, halaman semua ulasan, rata-rata bintang, pengingat (12 Des 2026) ----------

    /** Pesanan Selesai dibuat langsung, dengan riwayat Selesai pada waktu tertentu (untuk pengingat). */
    private function completedOrder(?User $user = null, string $email = 'budi@example.com', ?\DateTimeInterface $completedAt = null): Order
    {
        static $n = 0;
        $n++;
        $order = Order::create([
            'user_id' => $user?->id, 'public_ref' => (string) str()->uuid(), 'order_number' => "TF-RV-{$n}", 'access_token_hash' => str_repeat('a', 64),
            'idempotency_key' => "kunci-ulasan-{$n}", 'warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), 'customer_name' => 'Budi Uji', 'customer_email' => $email,
            'customer_phone' => '+6281234567890', 'shipping_address' => ['street' => 'Jl. Uji 1', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'shipping_courier' => 'jnt', 'shipping_service' => 'ez', 'status' => Order::COMPLETED, 'payment_status' => 'paid',
            'shipping_status' => 'delivered', 'subtotal' => 50000, 'discount_total' => 0, 'shipping_fee' => 10000, 'total' => 60000,
        ]);
        $order->items()->create(['product_variant_id' => $this->product->variants()->value('id'), 'sku_snapshot' => 'NAS-01', 'product_name_snapshot' => 'Nastar', 'variant_name_snapshot' => 'Standar', 'unit_price' => 50000, 'quantity' => 1, 'weight_gram_snapshot' => 500, 'line_total' => 50000]);
        $history = $order->histories()->create(['status_type' => 'order', 'from_status' => Order::SHIPPED, 'to_status' => Order::COMPLETED, 'source' => 'admin']);
        OrderStatusHistory::whereKey($history->id)->update(['created_at' => $completedAt ?? now()->subDays(2)]);

        return $order;
    }

    private function member(): User
    {
        return User::factory()->create();
    }

    /** @param  array<string, mixed>  $body */
    private function reviewWithPhotos(Order $order, array $photos, array $body = []): TestResponse
    {
        return $this->withSession(["order_access.{$order->public_ref}" => true])->withHeader('Accept', 'application/json')
            ->post("/api/v1/orders/{$order->public_ref}/reviews", ['sku' => 'NAS-01', 'rating' => 5, 'body' => 'Enak.', 'photos' => $photos, ...$body]);
    }

    public function test_review_photos_are_saved_again_as_webp_with_random_names_in_two_sizes(): void
    {
        Storage::fake('public');
        $order = $this->completedOrder();

        $this->reviewWithPhotos($order, [UploadedFile::fake()->image('rumah saya.jpg', 2400, 1800), UploadedFile::fake()->image('b.png', 400, 400)])->assertCreated();

        $photos = ProductReviewPhoto::orderBy('position')->get();
        $this->assertCount(2, $photos);
        $this->assertSame([1280, 960], [$photos[0]->width, $photos[0]->height]);
        $this->assertSame([400, 400], [$photos[1]->width, $photos[1]->height]);
        foreach ($photos as $photo) {
            $this->assertMatchesRegularExpression('#^reviews/[0-9a-f]{2}/[0-9a-f]{40}\.webp$#', $photo->path);
            $this->assertMatchesRegularExpression('#^reviews/[0-9a-f]{2}/[0-9a-f]{40}\.webp$#', $photo->thumb_path);
            $this->assertSame('image/webp', getimagesizefromstring(Storage::disk('public')->get($photo->path))['mime']);
            $thumb = getimagesizefromstring(Storage::disk('public')->get($photo->thumb_path));
            $this->assertLessThanOrEqual(320, max($thumb[0], $thumb[1]));
        }
        $this->assertStringNotContainsString('rumah', implode(',', Storage::disk('public')->allFiles()));
    }

    public function test_invalid_photo_uploads_are_refused_and_leave_no_files(): void
    {
        Storage::fake('public');
        $order = $this->completedOrder();

        $this->reviewWithPhotos($order, [UploadedFile::fake()->createWithContent('foto.jpg', '<?php echo 1;')])->assertUnprocessable();
        $this->reviewWithPhotos($order, [UploadedFile::fake()->create('foto.pdf', 10, 'application/pdf')])->assertUnprocessable();
        $this->reviewWithPhotos($order, [UploadedFile::fake()->image('besar.jpg')->size(6000)])->assertUnprocessable();
        $this->reviewWithPhotos($order, array_map(fn ($i) => UploadedFile::fake()->image("{$i}.jpg"), range(1, 4)))->assertUnprocessable();

        $this->assertSame(0, ProductReview::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_photos_need_order_access_a_completed_order_and_one_review_per_item(): void
    {
        Storage::fake('public');
        $owner = $this->member();
        $order = $this->completedOrder($owner);

        // Akun lain: jawaban sama dengan pesanan yang tidak ada.
        $this->actingAs($this->member())->withHeader('Accept', 'application/json')
            ->post("/api/v1/orders/{$order->public_ref}/reviews", ['sku' => 'NAS-01', 'rating' => 5, 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertNotFound();

        $order->update(['status' => Order::SHIPPED]);
        $this->actingAs($owner)->withHeader('Accept', 'application/json')
            ->post("/api/v1/orders/{$order->public_ref}/reviews", ['sku' => 'NAS-01', 'rating' => 5, 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertUnprocessable();
        $this->assertSame([], Storage::disk('public')->allFiles());

        $order->update(['status' => Order::COMPLETED]);
        $this->actingAs($owner)->withHeader('Accept', 'application/json')
            ->post("/api/v1/orders/{$order->public_ref}/reviews", ['sku' => 'NAS-01', 'rating' => 5, 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertCreated();
        $this->actingAs($owner)->withHeader('Accept', 'application/json')
            ->post("/api/v1/orders/{$order->public_ref}/reviews", ['sku' => 'NAS-01', 'rating' => 4, 'photos' => [UploadedFile::fake()->image('b.jpg')]])->assertUnprocessable();

        $this->assertSame(1, ProductReview::count());
        $this->assertCount(2, Storage::disk('public')->allFiles());
    }

    public function test_store_admin_hides_and_shows_with_audit_but_other_roles_cannot(): void
    {
        $review = ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'Sari P.', 'rating' => 4]);
        $url = "/api/v1/admin/product-reviews/{$review->public_id}/visibility";

        foreach (['owner', 'customer-service', 'warehouse', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->patchJson($url, ['is_published' => false])->assertForbidden();
        }
        $this->assertTrue($review->fresh()->is_published);

        $admin = $this->staff('store-admin');
        $this->actingAs($admin)->patchJson($url, ['is_published' => false])->assertOk()->assertJsonPath('data.is_published', false);
        $this->actingAs($admin)->patchJson($url, ['is_published' => true])->assertOk()->assertJsonPath('data.is_published', true);
        $this->actingAs($admin)->patchJson($url, ['is_published' => 'bukan'])->assertUnprocessable();
        // Admin Toko hanya sembunyikan dan tampilkan.
        $this->actingAs($admin)->deleteJson("/api/v1/admin/product-reviews/{$review->public_id}")->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/v1/admin/product-reviews/{$review->public_id}", ['author_name' => 'X', 'rating' => 1])->assertForbidden();

        $this->assertSame(['product_review.hidden', 'product_review.shown'], AuditLog::whereIn('action', ['product_review.hidden', 'product_review.shown'])->orderBy('id')->pluck('action')->all());
        $this->actingAs($this->staff('super-admin'))->patchJson($url, ['is_published' => false])->assertOk();
    }

    public function test_deleting_a_review_removes_its_photo_files(): void
    {
        Storage::fake('public');
        $order = $this->completedOrder();
        $this->reviewWithPhotos($order, [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')])->assertCreated();
        $this->assertCount(4, Storage::disk('public')->allFiles());

        $this->actingAs($this->staff('super-admin'))->deleteJson('/api/v1/admin/product-reviews/'.ProductReview::sole()->public_id)->assertOk();

        $this->assertSame(0, ProductReviewPhoto::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_privacy_erase_deletes_the_customers_reviews_and_photos(): void
    {
        Storage::fake('public');
        Notification::fake();
        $customer = $this->member();
        $order = $this->completedOrder($customer);
        $this->actingAs($customer)->withHeader('Accept', 'application/json')
            ->post("/api/v1/orders/{$order->public_ref}/reviews", ['sku' => 'NAS-01', 'rating' => 5, 'body' => 'Enak', 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertCreated();
        $other = ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'Lain L.', 'rating' => 3]);

        $this->actingAs($customer)->postJson('/api/v1/account/privacy-requests', ['type' => 'erase'])->assertCreated();
        $this->actingAs($this->staff('super-admin'))->postJson('/api/v1/admin/privacy-requests/'.PrivacyRequest::sole()->public_id.'/process')->assertOk();

        $this->assertSame([$other->id], ProductReview::pluck('id')->all());
        $this->assertSame(0, ProductReviewPhoto::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_star_average_counts_only_published_reviews_and_products_without_reviews_show_none(): void
    {
        $plain = Product::create(['name' => 'Kastengel', 'slug' => 'kastengel', 'is_published' => true]);
        $plain->variants()->create(['sku' => 'KAS-01', 'name' => 'Standar', 'price' => 40000, 'weight_gram' => 500, 'is_active' => true]);
        ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'A', 'rating' => 5]);
        ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'B', 'rating' => 2]);
        ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'C', 'rating' => 1, 'is_published' => false]);

        $this->assertSame([$this->product->id => ['avg' => 3.5, 'count' => 2]], app(StoreCatalogService::class)->ratings([$this->product->id, $plain->id]));

        $page = $this->get('/produk')->assertOk();
        $this->assertSame(1, substr_count($page->getContent(), 'class="tf-card-rating"'));
        $page->assertSee('3,5')->assertSee('(2)');
    }

    public function test_all_reviews_page_paginates_published_reviews_without_personal_data(): void
    {
        foreach (range(1, 12) as $i) {
            ProductReview::create(['product_id' => $this->product->id, 'author_name' => "Pembeli {$i}.", 'rating' => 4, 'body' => "Ulasan nomor {$i}"]);
        }
        ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'Rahasia R.', 'rating' => 1, 'is_published' => false]);

        $first = $this->get('/produk/nas-01/ulasan')->assertOk()->assertSee('Ulasan nomor 12')->assertDontSee('Ulasan nomor 2<')->assertDontSee('Rahasia R.')
            ->assertSee('<meta name="robots" content="noindex, follow">', false)->assertSee('rel="canonical"', false)->assertSee('hreflang="en"', false);
        $this->assertSame(10, substr_count($first->getContent(), 'class="tf-pd-avatar"'));
        $second = $this->get('/produk/nas-01/ulasan?halaman=2')->assertOk()->assertSee('Ulasan nomor 1<', false)->assertDontSee('Ulasan nomor 12');
        $this->assertSame(2, substr_count($second->getContent(), 'class="tf-pd-avatar"'));

        $this->get('/produk/NAS-01/ulasan')->assertRedirect('/produk/nas-01/ulasan');
        $this->get('/produk/tidak-ada/ulasan')->assertNotFound();
        $this->get('/produk/nas-01')->assertOk()->assertSee('/produk/nas-01/ulasan', false);
    }

    public function test_my_reviews_lists_pending_and_published_items_of_this_account_only(): void
    {
        $customer = $this->member();
        $order = $this->completedOrder($customer);
        $this->completedOrder($this->member());

        $this->actingAs($customer)->get('/akun/penilaian')->assertOk()->assertSee('Penilaian Saya');
        $this->actingAs($customer)->getJson('/api/v1/account/orders')->assertJsonPath('data.items.0.can_review', true);
        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=pending')->assertOk()
            ->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.ref', $order->public_ref)->assertJsonPath('data.items.0.sku', 'NAS-01');
        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=done')->assertJsonPath('data.meta.total', 0);

        $this->actingAs($customer)->postJson("/api/v1/orders/{$order->public_ref}/reviews", ['sku' => 'NAS-01', 'rating' => 4, 'body' => 'Mantap'])->assertCreated();
        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=pending')->assertJsonPath('data.meta.total', 0);
        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=done')->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.review.rating', 4);
        $this->actingAs($customer)->getJson('/api/v1/account/orders')->assertJsonPath('data.items.0.can_review', false);

        // Disembunyikan admin: hilang dari Penilaian Saya dan halaman pesanan, dan tidak bisa dinilai ulang.
        ProductReview::query()->update(['is_published' => false]);
        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=done')->assertJsonPath('data.meta.total', 0);
        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=pending')->assertJsonPath('data.meta.total', 0);
        $this->actingAs($customer)->getJson("/api/v1/orders/{$order->public_ref}")->assertJsonPath('data.items.0.review', null)->assertJsonPath('data.items.0.can_review', false);

        $this->actingAs($this->staff('store-admin'))->getJson('/api/v1/account/reviews')->assertForbidden();
    }

    public function test_my_reviews_never_splits_one_order_across_pages(): void
    {
        $customer = $this->member();
        $item = $this->completedOrder($customer)->items()->firstOrFail();
        foreach (range(1, 10) as $i) {
            $item->replicate()->save();
        }

        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=pending')
            ->assertOk()->assertJsonCount(11, 'data.items')->assertJsonPath('data.meta.last_page', 1);
    }

    public function test_review_reminder_is_emailed_once_and_skips_guests_without_email(): void
    {
        Mail::fake();
        $member = $this->completedOrder($this->member());
        $guest = $this->completedOrder(null, 'tamu@example.com');
        // Email checkout tamu opsional: tersimpan sebagai string kosong.
        $this->completedOrder(null, '');
        $this->completedOrder(null, 'baru@example.com', now()->subHours(3));
        $this->completedOrder(null, 'lama@example.com', now()->subDays(10));
        $reviewed = $this->completedOrder(null, 'sudah@example.com');
        ProductReview::create(['product_id' => $this->product->id, 'order_item_id' => $reviewed->items()->value('id'), 'author_name' => 'Budi U.', 'rating' => 5]);

        $this->artisan('reviews:remind')->expectsOutputToContain('2 pengingat ulasan dikirim')->assertSuccessful();
        $this->artisan('reviews:remind')->expectsOutputToContain('0 pengingat ulasan dikirim')->assertSuccessful();

        Mail::assertQueued(CustomerOrderUpdate::class, 2);
        Mail::assertQueued(CustomerOrderUpdate::class, fn (CustomerOrderUpdate $mail) => $mail->hasTo('budi@example.com') && $mail->messageKey === 'review_reminder_member');
        Mail::assertQueued(CustomerOrderUpdate::class, fn (CustomerOrderUpdate $mail) => $mail->hasTo('tamu@example.com') && $mail->messageKey === 'review_reminder');
        $this->assertEqualsCanonicalizing(["order:{$member->order_number}:review_reminder", "order:{$guest->order_number}:review_reminder"], CustomerNotification::pluck('event_key')->all());
        $this->assertSame(['mail'], CustomerNotification::distinct()->pluck('channel')->all());
    }

    // ---------- Bintang 5 otomatis 3 hari setelah Selesai (D-241) ----------

    private function autoRate(int $expected): void
    {
        Setting::where('key', 'reviews.auto_since')->update(['value' => now()->subDays(8)->toDateTimeString()]);
        $this->artisan('reviews:auto-rate')->expectsOutputToContain("{$expected} penilaian otomatis dibuat")->assertSuccessful();
    }

    private function refund(Order $order, string $status): void
    {
        $order->refunds()->forceCreate([
            'public_ref' => (string) str()->uuid(), 'refund_number' => 'RF-'.str()->random(8), 'idempotency_key' => str()->random(20), 'reason_type' => 'damaged', 'contact_preference' => 'email', 'terms_version' => '1', 'terms_accepted_at' => now(),
            'description' => 'Rusak', 'requester_email' => 'budi@example.com', 'requested_amount' => 50000, 'status' => $status, 'due_at' => now()->addDays(7),
        ]);
    }

    public function test_auto_rating_is_created_once_after_three_days_and_skips_the_excluded_orders(): void
    {
        $due = $this->completedOrder(null, '', now()->subDays(4));
        $rejected = $this->completedOrder(null, '', now()->subDays(4));
        $this->refund($rejected, Refund::REJECTED);

        $this->completedOrder(null, '', now()->subDays(2));
        $this->completedOrder(null, '', now()->subDays(9)); // Selesai sebelum rilis.
        $this->refund($this->completedOrder(null, '', now()->subDays(4)), Refund::SUBMITTED);
        $this->completedOrder(null, '', now()->subDays(4))->update(['customer_name' => PrivacyService::ERASED_NAME]);
        $reviewed = $this->completedOrder(null, '', now()->subDays(4));
        ProductReview::create(['product_id' => $this->product->id, 'order_item_id' => $reviewed->items()->value('id'), 'author_name' => 'Budi U.', 'rating' => 2]);

        $this->autoRate(2);
        $this->autoRate(0);

        $auto = ProductReview::where('is_auto', true)->get();
        $this->assertEqualsCanonicalizing([$due->items()->value('id'), $rejected->items()->value('id')], $auto->pluck('order_item_id')->all());
        $this->assertSame([5], $auto->pluck('rating')->unique()->all());
        $this->assertSame(['Budi U.'], $auto->pluck('author_name')->unique()->all());
        $this->assertSame(2, ProductReview::where('order_item_id', $reviewed->items()->value('id'))->sole()->rating);
    }

    public function test_auto_rating_stays_out_of_the_store_until_the_customer_sends_it_once(): void
    {
        $customer = $this->member();
        $order = $this->completedOrder($customer, 'budi@example.com', now()->subDays(4));
        $this->autoRate(1);

        $this->assertSame([], app(StoreCatalogService::class)->ratings([$this->product->id]));
        $this->get('/produk/nas-01')->assertOk()->assertDontSee('Budi U.');
        $this->get('/produk/nas-01/ulasan')->assertOk()->assertDontSee('Budi U.');

        $this->actingAs($customer)->getJson('/api/v1/account/orders')->assertJsonPath('data.items.0.can_review', true);
        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=pending')->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.auto_rating', 5);
        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=done')->assertJsonPath('data.meta.total', 0);
        $this->actingAs($customer)->getJson("/api/v1/orders/{$order->public_ref}")
            ->assertJsonPath('data.items.0.can_review', true)->assertJsonPath('data.items.0.auto_rating', 5)->assertJsonPath('data.items.0.review', null);

        $url = "/api/v1/orders/{$order->public_ref}/reviews";
        $this->actingAs($customer)->postJson($url, ['sku' => 'NAS-01', 'rating' => 3, 'body' => 'Cukup.'])->assertCreated();
        $this->actingAs($customer)->postJson($url, ['sku' => 'NAS-01', 'rating' => 1])->assertUnprocessable();

        $review = ProductReview::sole();
        $this->assertSame([3, 'Cukup.', true, false], [$review->rating, $review->body, $review->is_published, $review->is_auto]);
        $this->assertSame([$this->product->id => ['avg' => 3.0, 'count' => 1]], app(StoreCatalogService::class)->ratings([$this->product->id]));
        $this->actingAs($customer)->getJson('/api/v1/account/reviews?status=done')->assertJsonPath('data.meta.total', 1);
    }

    public function test_staff_see_auto_ratings_labelled_but_cannot_publish_change_or_delete_them(): void
    {
        $this->completedOrder(null, '', now()->subDays(4));
        $this->autoRate(1);
        ProductReview::create(['product_id' => $this->product->id, 'author_name' => 'Sari P.', 'rating' => 4, 'is_published' => false]);
        $review = ProductReview::where('is_auto', true)->sole();

        $this->actingAs($this->staff('super-admin'));
        $this->getJson('/api/v1/admin/product-reviews?is_published=auto')->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.is_auto', true)->assertJsonPath('data.items.0.author_name', 'Budi U.');
        $this->getJson('/api/v1/admin/product-reviews?is_published=0')->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.is_auto', false);

        $url = "/api/v1/admin/product-reviews/{$review->public_id}";
        $this->patchJson("{$url}/visibility", ['is_published' => true])->assertUnprocessable();
        $this->patchJson($url, ['author_name' => 'X', 'rating' => 5, 'is_published' => true])->assertUnprocessable();
        $this->deleteJson($url)->assertUnprocessable();
        $this->assertFalse($review->fresh()->is_published);
    }
}
