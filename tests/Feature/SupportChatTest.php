<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Store\SupportChatController;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\Product;
use App\Models\Refund;
use App\Models\ReplyTemplate;
use App\Models\Setting;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ConnectionChannels;
use App\Services\CustomerNotifier;
use App\Services\RefundService;
use App\Services\SupportChatService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** D-283: chat pelanggan dengan CS di website. */
class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'budi@example.com';

    private User $cs;

    protected function setUp(): void
    {
        parent::setUp();

        // Senin 10.00 WIB: toko buka.
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00', 'Asia/Jakarta'));
        $this->seed(DatabaseSeeder::class);
        Mail::fake();
        $this->cs = $this->staff('customer-service');
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['name' => 'Sari Staf', 'mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function customer(): User
    {
        return User::factory()->create(['name' => 'Ibu Wati']);
    }

    private function order(array $override = []): Order
    {
        static $n = 0;
        $n++;

        return Order::create([
            'public_ref' => (string) str()->uuid(), 'order_number' => 'TF2612-'.str_pad((string) (900000 + $n), 6, '0'), 'idempotency_key' => "chat-{$n}", 'status' => Order::COMPLETED,
            'customer_name' => 'Budi', 'customer_email' => self::EMAIL, 'customer_phone' => '+6281234567890',
            'shipping_address' => ['street' => 'Jl. Uji 1', 'district' => 'Klojen', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65111'],
            'subtotal' => 100000, 'discount_total' => 0, 'shipping_fee' => 10000, 'total' => 110000, 'payment_status' => 'paid', 'shipping_status' => 'delivered', 'shipping_courier' => 'jnt', 'shipping_service' => 'ez', 'access_token_hash' => hash('sha256', "chat-{$n}"),
            'warehouse_id' => Warehouse::where('code', 'MLG')->value('id'), ...$override,
        ]);
    }

    /** Memulai chat tamu dan mengembalikan token cookie-nya. */
    private function guest(string $contact = self::EMAIL): string
    {
        $this->app['auth']->forgetGuards();
        $response = $this->postJson('/api/v1/support-chat', ['name' => 'Budi', 'contact' => $contact])->assertCreated();

        return $response->getCookie(SupportChatController::COOKIE)->getValue();
    }

    private function say(string $token, string $body): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->postJson('/api/v1/support-chat/messages', ['body' => $body]);
    }

    private function read(string $token): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->getJson('/api/v1/support-chat');
    }

    private function admin(string $method, string $path, array $body = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->cs)->json($method, "/api/v1/admin/support-chats{$path}", $body);
    }

    public function test_guest_and_cs_talk_and_the_chat_survives_a_new_visit_without_leaking_the_staff_name(): void
    {
        $token = $this->guest();
        $this->assertDatabaseMissing('support_chats', ['guest_token_hash' => $token]);
        $this->say($token, 'Halo, apakah toko buka?')->assertCreated();
        $chat = SupportChat::sole();
        $this->assertNotNull($chat->waiting_since);
        $this->assertContains('chat_message', $this->cs->notifications->pluck('data.event')->all());

        $this->admin('GET', "/{$chat->public_id}")->assertOk()->assertJsonPath('data.chat.name', 'Budi')->assertJsonPath('data.messages.1.body', 'Halo, apakah toko buka?');
        $this->admin('POST', "/{$chat->public_id}/reply", ['body' => 'Buka sampai pukul 16.00.'])->assertCreated();
        $this->assertNull($chat->fresh()->waiting_since);

        $this->flushSession();
        $state = $this->read($token)->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.unread', 1);
        $this->assertSame('Buka sampai pukul 16.00.', collect($state->json('data.messages'))->last()['body']);
        $this->assertStringNotContainsString('Sari', $state->getContent());
    }

    public function test_photos_become_private_webp_only_the_owner_and_cs_can_open_and_are_deleted_with_the_chat(): void
    {
        Storage::fake('local');
        $token = $this->guest();
        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)
            ->post('/api/v1/support-chat/messages', ['photo' => UploadedFile::fake()->image('kue.jpg', 60, 40)], ['Accept' => 'application/json'])->assertCreated();
        $message = SupportChatMessage::whereNotNull('photo_path')->sole();
        $this->assertStringEndsWith('.webp', $message->photo_path);
        Storage::disk('local')->assertExists($message->photo_path);

        $url = "/api/v1/support-chat/photos/{$message->id}";
        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');
        // Tamu lain dengan percakapannya sendiri (lewat service: cookie di tes menempel ke permintaan berikutnya).
        $other = str_repeat('b', 64);
        app(SupportChatService::class)->open(null, $other, ['name' => 'Ani', 'contact' => 'ani@example.test'], 'id');
        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withCookie(SupportChatController::COOKIE, $other)->getJson($url)->assertNotFound();

        $chat = $message->chat;
        $admin = "/{$chat->public_id}/photos/{$message->id}";
        $this->admin('GET', $admin)->assertNotFound();
        $this->admin('GET', "/{$chat->public_id}")->assertOk()->assertJsonMissingPath('data.messages.1.photo_path');
        $this->admin('GET', $admin)->assertOk();

        app(SupportChatService::class)->close($chat, 'customer');
        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->getJson($url)->assertNotFound();
        $this->travel(SupportChatService::RETENTION_DAYS + 1)->days();
        app(SupportChatService::class)->prune();
        Storage::disk('local')->assertMissing($message->photo_path);
    }

    public function test_only_jpg_or_png_photos_are_accepted(): void
    {
        Storage::fake('local');
        $token = $this->guest();
        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)
            ->post('/api/v1/support-chat/messages', ['photo' => UploadedFile::fake()->create('x.svg', 2, 'image/svg+xml')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_every_customer_message_rings_again_without_piling_up(): void
    {
        $super = $this->staff('super-admin');
        $token = $this->guest();
        $this->say($token, 'Halo')->assertCreated();
        $first = $this->cs->unreadNotifications()->sole()->id;
        $this->say($token, 'Pesanan saya sudah dikirim?')->assertCreated();

        $this->assertNotSame($first, $this->cs->unreadNotifications()->sole()->id);
        $this->assertCount(1, $super->unreadNotifications()->get());
    }

    public function test_guest_must_leave_a_name_and_a_valid_contact(): void
    {
        $this->postJson('/api/v1/support-chat', [])->assertUnprocessable();
        $this->postJson('/api/v1/support-chat', ['name' => 'Budi', 'contact' => 'bukan kontak'])->assertUnprocessable();
        $this->postJson('/api/v1/support-chat/messages', ['body' => 'Halo'])->assertUnprocessable();
        $this->assertSame(0, SupportChat::count());

        $this->guest('0812 3456 7890');
        $this->assertSame('+6281234567890', SupportChat::sole()->guest_contact);
    }

    public function test_member_chat_belongs_to_the_account_and_other_visitors_never_see_it(): void
    {
        $member = $this->customer();
        $this->actingAs($member)->postJson('/api/v1/support-chat/messages', ['body' => 'Pesan rahasia'])->assertCreated();
        $this->assertSame($member->id, SupportChat::sole()->user_id);

        $other = $this->actingAs($this->customer())->getJson('/api/v1/support-chat')->assertOk()->assertJsonPath('data.status', 'none');
        $this->assertStringNotContainsString('rahasia', $other->getContent());
        $this->assertStringNotContainsString('rahasia', $this->read(str_repeat('x', 64))->assertJsonPath('data.status', 'none')->getContent());

        $this->app['auth']->forgetGuards();
        $this->actingAs($member)->getJson('/api/v1/support-chat')->assertJsonPath('data.status', 'open');
    }

    public function test_a_member_takes_over_the_guest_chat_only_when_the_contact_is_theirs(): void
    {
        $token = $this->guest();
        $this->say($token, 'Pesan tamu')->assertCreated();
        $as = fn (User $user) => $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->actingAs($user);

        $other = User::factory()->create();
        $as($other)->getJson('/api/v1/support-chat')->assertJsonPath('data.status', 'none')->assertJsonCount(0, 'data.messages');
        $as($other)->postJson('/api/v1/support-chat/messages', ['body' => 'Pesan member'])->assertCreated();
        $this->assertSame($other->id, SupportChat::latest('id')->firstOrFail()->user_id);

        $owner = User::factory()->create(['email' => self::EMAIL]);
        $as($owner)->getJson('/api/v1/support-chat')->assertJsonPath('data.status', 'open');
    }

    public function test_badge_counts_unanswered_messages_and_a_reply_clears_it_and_the_notification(): void
    {
        $token = $this->guest();
        $this->say($token, 'Halo')->assertCreated();
        $this->say($token, 'Masih ada?')->assertCreated();
        $chat = SupportChat::sole();
        $this->assertSame('Pesan chat baru dari Budi', $this->cs->unreadNotifications()->sole()->data['title']);

        $this->admin('GET', "/{$chat->public_id}")->assertOk();
        $this->admin('GET', '/unanswered')->assertJsonPath('data.unanswered', 2);

        $this->admin('POST', "/{$chat->public_id}/reply", ['body' => 'Ada, Kak'])->assertCreated();
        $this->admin('GET', '/unanswered')->assertJsonPath('data.unanswered', 0);
        $this->assertSame(0, $this->cs->unreadNotifications()->count());
    }

    public function test_only_customer_service_and_super_admin_can_open_chats_and_every_opening_is_logged(): void
    {
        $this->say($this->guest(), 'Halo')->assertCreated();
        $id = SupportChat::sole()->public_id;

        foreach (['store-admin', 'owner', 'warehouse', 'marketing'] as $role) {
            $user = $this->staff($role);
            $this->admin('GET', '', as: $user)->assertForbidden();
            $this->admin('GET', "/{$id}", as: $user)->assertForbidden();
            $this->admin('POST', "/{$id}/reply", ['body' => 'x'], $user)->assertForbidden();
        }
        $this->actingAs($this->customer())->getJson("/api/v1/admin/support-chats/{$id}")->assertForbidden();
        $this->assertSame(0, AuditLog::where('action', 'chat.viewed')->count());

        // Isi tidak bisa diambil lewat polling tanpa membuka (dan tercatat) lebih dulu; daftar tidak memuat isi.
        $this->admin('GET', "/{$id}/messages")->assertStatus(409);
        $this->assertStringNotContainsString('Halo', $this->admin('GET', '')->assertOk()->assertJsonPath('data.items.0.unread', 1)->getContent());
        $this->admin('GET', "/{$id}")->assertOk();
        $this->admin('GET', "/{$id}/messages")->assertOk();
        $this->admin('GET', "/{$id}", as: $this->staff('super-admin'))->assertOk();
        $this->assertSame(2, AuditLog::where('action', 'chat.viewed')->count());
    }

    public function test_an_ended_chat_is_hidden_from_the_customer_but_not_from_staff(): void
    {
        $token = $this->guest();
        $this->say($token, 'Pertama')->assertCreated();
        $first = SupportChat::sole();
        $this->admin('POST', "/{$first->public_id}/reply", ['body' => 'Balasan pertama'])->assertCreated();
        // Selama chat berjalan, semuanya terlihat.
        $this->read($token)->assertJsonPath('data.unread', 1)->assertJsonCount(3, 'data.messages');
        $this->admin('POST', "/{$first->public_id}/close")->assertOk();
        $this->admin('POST', "/{$first->public_id}/reply", ['body' => 'Terlambat'])->assertUnprocessable();
        $closed = $this->read($token)->assertJsonPath('data.status', 'closed')->assertJsonPath('data.unread', 0)->assertJsonCount(1, 'data.messages')->assertJsonPath('data.messages.0.type', 'ended_staff');
        $this->assertSame($closed->json('data.messages.0.id'), $closed->json('data.from_id'));

        // Sesi tamu berakhir bersama chatnya: menulis atau memulai lagi butuh nama dan kontak, dan tokennya baru.
        $this->say($token, 'Kedua')->assertJsonValidationErrors(['contact' => 'identity_required']);
        $start = fn (array $body) => $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->postJson('/api/v1/support-chat', $body);
        $start(['topic' => 'other'])->assertJsonValidationErrors(['name', 'contact']);
        $next = $start(['topic' => 'other', 'name' => 'Sari', 'contact' => 'sari@example.test'])->assertCreated()->getCookie(SupportChatController::COOKIE)->getValue();
        $this->assertNotSame($token, $next);
        $this->assertSame('sari@example.test', SupportChat::latest('id')->first()->guest_contact);
        $token = $next;
        $state = $this->say($token, 'Kedua')->assertCreated()->assertJsonPath('data.status', 'open');
        $this->assertSame(2, SupportChat::count());
        $this->assertSame(['Kedua'], collect($state->json('data.messages'))->where('sender', 'customer')->pluck('body')->values()->all());

        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->postJson('/api/v1/support-chat/end')->assertOk()->assertJsonPath('data.status', 'closed')->assertCookieExpired(SupportChatController::COOKIE);
        $this->assertSame('customer', SupportChat::latest('id')->first()->closed_by);
        $this->assertStringContainsString('Balasan pertama', $this->admin('GET', "/{$first->public_id}")->assertOk()->getContent());
    }

    public function test_an_order_is_linked_only_when_it_matches_the_customer(): void
    {
        $mine = $this->order();
        $other = $this->order(['customer_email' => 'lain@example.com', 'customer_phone' => '+6289999999999']);
        $token = $this->guest();

        $this->say($token, "Pesanan {$other->order_number}")->assertCreated();
        $chat = SupportChat::sole();
        $this->assertNull($chat->order_id);
        $this->admin('POST', "/{$chat->public_id}/order", ['order_number' => $other->order_number])->assertUnprocessable();

        $this->say($token, "Maaf, maksud saya {$mine->order_number}")->assertCreated();
        $this->assertSame($mine->id, $chat->fresh()->order_id);
    }

    public function test_refund_form_card_only_needs_an_order_that_can_still_be_claimed(): void
    {
        $order = $this->order();
        $order->items()->create(['product_name_snapshot' => 'Nastar', 'variant_name_snapshot' => 'Standar', 'sku_snapshot' => 'NAS-01', 'unit_price' => 100000, 'quantity' => 1, 'line_total' => 100000, 'weight_gram_snapshot' => 500]);
        $token = $this->guest();
        $this->say($token, "Pesanan {$order->order_number} rusak")->assertCreated();
        $chat = SupportChat::sole();

        $order->forceFill(['status' => Order::SHIPPED])->save();
        $this->admin('POST', "/{$chat->public_id}/refund-form")->assertUnprocessable();
        $order->forceFill(['status' => Order::COMPLETED])->save();
        $this->admin('POST', "/{$chat->public_id}/refund-form")->assertCreated();

        $card = collect($this->read($token)->json('data.messages'))->last();
        $this->assertSame(['refund_form', '/ajukan-refund?order='.$order->order_number], [$card['type'], $card['url']]);
        // Nomor dan kontak dari kartu langsung membuka form.
        $this->postJson('/api/v1/refunds/lookup', ['order_number' => $card['body'], 'contact' => $card['contact']])->assertOk()->assertJsonPath('data.windows.claim.open', true)->assertJsonPath('data.request', 'opened');
    }

    private function claimable(float $daysAgo = 1, array $override = []): Order
    {
        $order = $this->order($override);
        $order->items()->create(['product_name_snapshot' => 'Nastar', 'variant_name_snapshot' => 'Standar', 'sku_snapshot' => 'NAS-01', 'unit_price' => 100000, 'quantity' => 1, 'line_total' => 100000, 'weight_gram_snapshot' => 500]);
        $order->shipment()->create(['provider' => 'manual', 'courier_code' => 'jnt', 'service_code' => 'ez', 'waybill_id' => 'RESI'.$order->id, 'status' => 'delivered', 'shipping_fee' => 10000, 'delivered_at' => now()->subDays($daysAgo)]);

        return $order;
    }

    private function ask(User $user, array $body): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/support-chat', $body);
    }

    private function refundState(Order $order): ?string
    {
        return app(RefundService::class)->requestState($order->fresh());
    }

    public function test_a_topic_is_chosen_first_and_an_unknown_order_leaves_no_empty_chat(): void
    {
        $user = $this->customer();
        $this->actingAs($user)->getJson('/api/v1/support-chat')->assertJsonPath('data.needs_topic', true);
        $this->ask($user, ['topic' => 'gratis'])->assertJsonValidationErrors('topic');
        // Pesanan orang lain, tanpa kontak pemesannya.
        $this->ask($user, ['topic' => 'refund', 'order_number' => $this->claimable()->order_number])->assertJsonValidationErrors(['order_number' => 'order_not_found']);
        $this->assertSame(0, SupportChat::count());

        $this->ask($user, ['topic' => 'product'])->assertCreated()->assertJsonPath('data.needs_topic', false)->assertJsonPath('data.messages.1.body', 'Perihal: Tanya Produk');
        $this->assertSame(['product', null, null], array_values(SupportChat::sole()->only(['topic', 'waiting_since', 'refund_requested_at'])));
        $this->admin('GET', '?topic=refund')->assertJsonPath('data.meta.total', 0);
    }

    public function test_a_member_attaches_an_order_to_any_topic_without_asking_for_a_refund(): void
    {
        $user = $this->customer();
        $order = $this->claimable(1, ['user_id' => $user->id]);
        $this->actingAs($user)->getJson('/api/v1/account/orders?page=1')->assertOk()
            ->assertJsonPath('data.items.0.order_number', $order->order_number)->assertJsonPath('data.items.0.refund_state', 'open');
        $this->ask($user, ['topic' => 'order', 'order_number' => $this->claimable()->order_number])->assertJsonValidationErrors(['order_number' => 'order_not_found']);

        $this->ask($user, ['topic' => 'order', 'order_number' => $order->order_number])->assertCreated()
            ->assertJsonPath('data.messages.1.body', "Perihal: Status Pesanan ({$order->order_number})");
        $chat = SupportChat::sole();
        $this->assertSame([$order->id, null, null], [$chat->order_id, $chat->refund_requested_at, $chat->waiting_since]);
        $this->assertSame('open', $this->refundState($order));

        // Permintaan refund satu pesanan tidak ikut pindah ke pesanan lain yang disematkan.
        $this->ask($user, ['topic' => 'refund', 'order_number' => $order->order_number])->assertCreated();
        $other = $this->claimable(1, ['user_id' => $user->id]);
        $this->ask($user, ['topic' => 'payment', 'order_number' => $other->order_number])->assertCreated();
        $this->assertSame(['open', 'open'], [$this->refundState($order), $this->refundState($other)]);
    }

    public function test_refund_starts_in_chat_and_waiting_for_cs_does_not_cost_the_customer_the_claim_window(): void
    {
        $user = $this->customer();
        $order = $this->claimable(6.5, ['user_id' => $user->id]);
        $body = ['topic' => 'refund', 'order_number' => $order->order_number];
        $this->ask($user, $body)->assertCreated();
        $asked = now();
        $this->ask($user, $body)->assertCreated();

        $chat = SupportChat::sole();
        $this->assertSame(1, $chat->messages()->where('type', SupportChatMessage::TOPIC)->count());
        $this->assertSame([$order->id, 'waiting'], [$chat->order_id, $this->refundState($order)]);
        $this->assertNotNull($chat->waiting_since);
        $this->assertContains('chat_message', $this->cs->notifications->pluck('data.event')->all());
        $this->admin('GET', '?status=waiting&topic=refund')->assertJsonPath('data.items.0.topic', 'refund')->assertJsonPath('data.meta.total', 1);

        Carbon::setTestNow(now()->addDay());
        $this->admin('POST', "/{$chat->public_id}/refund-form")->assertCreated();
        $complaint = Complaint::sole();
        $this->assertTrue($asked->equalTo($complaint->reported_at));
        $this->assertSame(['opened', null], [$this->refundState($order), $chat->fresh()->refund_requested_at]);

        // Izinnya habis setelah 3 hari.
        Carbon::setTestNow(now()->addDays(3)->addMinute());
        $this->assertSame('closed', $this->refundState($order));
    }

    public function test_cs_declines_with_a_reason_the_customer_can_read_and_may_ask_again(): void
    {
        $user = $this->customer();
        $order = $this->claimable(1, ['user_id' => $user->id]);
        $this->ask($user, ['topic' => 'refund', 'order_number' => $order->order_number])->assertCreated();
        $path = '/'.SupportChat::sole()->public_id.'/refund-decline';

        $this->admin('POST', $path, ['reason' => 'Ya'])->assertJsonValidationErrors('reason');
        $this->admin('POST', $path, ['reason' => 'Kue sudah habis dimakan.'], $this->staff('store-admin'))->assertForbidden();
        $this->admin('POST', $path, ['reason' => 'Kue sudah habis dimakan.'])->assertCreated();
        $this->admin('POST', $path, ['reason' => 'Kue sudah habis dimakan.'])->assertJsonValidationErrors('reason');

        $last = collect($this->actingAs($user)->getJson('/api/v1/support-chat')->json('data.messages'))->last();
        $this->assertStringContainsString('Kue sudah habis dimakan.', $last['body']);
        $this->assertSame(1, AuditLog::where('action', 'chat.refund_declined')->count());
        $this->assertSame([0, 'open'], [Complaint::count(), $this->refundState($order)]);
        $this->ask($user, ['topic' => 'refund', 'order_number' => $order->order_number])->assertCreated();
        $this->assertSame('waiting', $this->refundState($order));
    }

    public function test_a_guest_proves_the_order_with_its_contact_and_a_missing_number_can_be_linked_later(): void
    {
        $order = $this->claimable();
        $token = $this->guest('ani@example.test');
        $post = function (array $body) use ($token) {
            $this->app['auth']->forgetGuards();

            return $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->postJson('/api/v1/support-chat', $body);
        };
        $post(['topic' => 'refund', 'order_number' => $order->order_number])->assertJsonValidationErrors('order_number');
        $post(['topic' => 'refund', 'order_number' => $order->order_number, 'order_contact' => 'ani@example.test'])->assertJsonValidationErrors('order_number');
        $post(['topic' => 'refund', 'order_number' => $order->order_number, 'order_contact' => self::EMAIL])->assertCreated();
        $this->assertSame('waiting', $this->refundState($order));

        $user = $this->customer();
        $mine = $this->claimable(1, ['user_id' => $user->id]);
        $this->ask($user, ['topic' => 'refund'])->assertCreated();
        $chosen = now();
        Carbon::setTestNow(now()->addHour());
        $chat = SupportChat::where('user_id', $user->id)->sole();
        $this->admin('POST', "/{$chat->public_id}/order", ['order_number' => $mine->order_number])->assertOk();
        $this->assertTrue($chosen->equalTo($chat->fresh()->refund_requested_at));
    }

    public function test_refund_news_appears_in_the_open_chat_without_counting_as_a_cs_reply(): void
    {
        $order = $this->claimable();
        $token = $this->guest();
        $this->say($token, "Pesanan {$order->order_number} rusak")->assertCreated();
        $refund = Refund::create([
            'public_ref' => (string) str()->uuid(), 'refund_number' => 'RF2612-000009', 'order_id' => $order->id, 'requester_email' => self::EMAIL, 'requester_phone' => '+6281234567890', 'contact_preference' => 'whatsapp', 'idempotency_key' => 'kabar', 'reason_type' => 'damaged',
            'customer_choice' => 'refund', 'description' => 'Uji kabar', 'requested_amount' => 10000, 'status' => Refund::SUBMITTED, 'terms_version' => 'v1', 'terms_accepted_at' => now(), 'due_at' => now()->addDays(7),
        ]);
        app(CustomerNotifier::class)->refund($refund, 'approved');

        $state = $this->read($token)->assertJsonPath('data.unread', 1);
        $news = collect($state->json('data.messages'))->last();
        $this->assertSame(['refund_update', 'Refund RF2612-000009 disetujui'], [$news['type'], $news['body']]);
        // Tautan bertanda tangan: status saja, tanpa data pribadi.
        $this->assertStringContainsString('signature=', $news['url']);
        $this->assertNotNull(SupportChat::sole()->waiting_since);

        app(SupportChatService::class)->close(SupportChat::sole(), 'customer');
        app(CustomerNotifier::class)->refund($refund, 'rejected');
        $this->assertSame(1, SupportChatMessage::where('type', SupportChatMessage::REFUND_UPDATE)->count());
    }

    public function test_refund_form_card_is_used_up_once_the_customer_submits_the_form(): void
    {
        $order = $this->order();
        $token = $this->guest();
        $this->say($token, "Pesanan {$order->order_number} rusak")->assertCreated();
        $chat = SupportChat::sole();
        $card = fn () => $chat->messages()->create(['sender' => SupportChatMessage::STAFF, 'type' => SupportChatMessage::REFUND_FORM, 'body' => $order->order_number]);
        $refund = fn (Order $for, int $n) => Refund::create([
            'public_ref' => (string) str()->uuid(), 'refund_number' => "RF2612-00000{$n}", 'order_id' => $for->id, 'requester_email' => self::EMAIL, 'requester_phone' => '+6281234567890', 'contact_preference' => 'whatsapp', 'idempotency_key' => "used-{$n}", 'reason_type' => 'damaged',
            'customer_choice' => 'refund', 'description' => 'Uji kartu', 'requested_amount' => 10000, 'status' => Refund::SUBMITTED, 'terms_version' => 'v1', 'terms_accepted_at' => now(), 'due_at' => now()->addDays(7),
        ]);

        $first = $card();
        Carbon::setTestNow(now()->addMinute());
        $refund($this->order(), 1);
        $this->read($token)->assertJsonPath('data.used_forms', []);

        $refund($order, 2);
        // Kartu lama tidak dikirim ulang, tetapi statusnya tetap sampai.
        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->getJson("/api/v1/support-chat?after={$first->id}")
            ->assertOk()->assertJsonPath('data.messages', [])->assertJsonPath('data.used_forms', [$first->id]);

        // CS mengirim form lagi: kartu baru bisa diisi, yang lama tetap mati.
        Carbon::setTestNow(now()->addMinute());
        $card();
        $this->read($token)->assertJsonPath('data.used_forms', [$first->id]);
    }

    public function test_refund_form_card_gives_a_guest_only_the_contact_they_typed_and_a_member_the_order_contact(): void
    {
        $member = User::factory()->create();
        foreach ([[null, '+6281234567890', '+6281234567890'], [$member, null, self::EMAIL]] as [$user, $guestContact, $expected]) {
            $order = $this->order(['user_id' => $user?->id]);
            $chat = SupportChat::create(['user_id' => $user?->id, 'guest_contact' => $guestContact, 'order_id' => $order->id, 'locale' => 'id', 'status' => SupportChat::OPEN, 'last_message_at' => now()]);
            $card = $chat->messages()->create(['sender' => SupportChatMessage::STAFF, 'type' => SupportChatMessage::REFUND_FORM, 'body' => $order->order_number]);
            $this->assertSame($expected, app(SupportChatService::class)->cardContact($card, $chat));
        }

        // Pesanan yang bukan milik akun ini, dan jenis pesan lain, tidak membawa kontak.
        $card->body = $this->order()->order_number;
        $this->assertNull(app(SupportChatService::class)->cardContact($card, $chat));
        $card->type = SupportChatMessage::WHATSAPP;
        $this->assertNull(app(SupportChatService::class)->cardContact($card, $chat));
    }

    public function test_whatsapp_is_offered_only_through_a_card_from_cs(): void
    {
        $token = $this->guest();
        $this->assertStringNotContainsString('wa.me', $this->say($token, 'Minta nomor WhatsApp')->getContent());
        $chat = SupportChat::sole();

        $this->admin('POST', "/{$chat->public_id}/whatsapp")->assertCreated();
        $this->assertStringStartsWith('https://wa.me/', collect($this->read($token)->json('data.messages'))->last()['url']);

        Setting::updateOrCreate(['key' => ConnectionChannels::KEY], ['value' => 'email']);
        $this->admin('POST', "/{$chat->public_id}/whatsapp")->assertUnprocessable();
    }

    public function test_staff_are_reminded_once_after_ten_minutes_in_opening_hours_only(): void
    {
        $service = app(SupportChatService::class);
        $admin = $this->staff('super-admin');
        $this->say($this->guest(), 'Halo')->assertCreated();

        $this->assertSame(0, $service->remindWaiting());
        Carbon::setTestNow(now()->addMinutes(11));
        $this->assertSame(1, $service->remindWaiting());
        $this->assertSame(0, $service->remindWaiting());
        $this->assertContains('chat_waiting', $admin->notifications->pluck('data.event')->all());

        // Pesan malam hari: pengingat baru jalan setelah toko buka 10 menit.
        SupportChat::query()->update(['reminded_at' => null]);
        Carbon::setTestNow(Carbon::parse('2026-12-28 20:00', 'Asia/Jakarta'));
        $this->assertSame(0, $service->remindWaiting());
        Carbon::setTestNow(Carbon::parse('2026-12-29 09:05', 'Asia/Jakarta'));
        $this->assertSame(0, $service->remindWaiting());
        Carbon::setTestNow(Carbon::parse('2026-12-29 09:11', 'Asia/Jakarta'));
        $this->assertSame(1, $service->remindWaiting());
    }

    public function test_quiet_chats_end_after_three_days_and_are_deleted_75_days_later(): void
    {
        $service = app(SupportChatService::class);
        $this->say($this->guest(), 'Halo')->assertCreated();

        Carbon::setTestNow(now()->addDays(3)->subMinute());
        $this->assertSame(0, $service->closeIdle());
        Carbon::setTestNow(now()->addMinutes(2));
        $this->assertSame(1, $service->closeIdle());
        $this->assertSame('idle', SupportChat::sole()->closed_by);

        Carbon::setTestNow(now()->addDays(75)->subMinute());
        $this->assertSame(0, $service->prune());
        Carbon::setTestNow(now()->addMinutes(2));
        $this->assertSame(1, $service->prune());
        $this->assertSame(0, SupportChatMessage::count());
    }

    public function test_store_page_has_no_whatsapp_link_in_the_chat_but_the_contact_page_keeps_it(): void
    {
        $home = $this->get('/')->assertOk()->getContent();
        $chat = substr($home, strpos($home, 'id="tf-chat-data"'));
        $this->assertStringNotContainsString('wa.me', substr($chat, 0, strpos($chat, 'tf-support-chat-data')));
        $this->assertStringContainsString('Bicara dengan CS', $chat);
        $this->get('/kontak')->assertOk()->assertSee('https://wa.me/', false);
    }

    public function test_templates_for_quick_replies_need_an_opened_chat_and_fill_the_customer_name(): void
    {
        ReplyTemplate::create(['title' => 'Salam chat', 'body' => 'Halo {nama}, {no_pesanan}', 'scope' => 'chat']);
        ReplyTemplate::create(['title' => 'Khusus refund', 'body' => 'x', 'scope' => 'refund']);
        $this->guest();
        $url = '/api/v1/admin/support-chats/'.SupportChat::sole()->public_id;

        $this->actingAs($this->cs)->getJson("{$url}/templates")->assertNotFound();
        $this->getJson($url)->assertOk();
        $items = collect($this->getJson("{$url}/templates")->assertOk()->json('data.items'));

        $this->assertSame('Halo Budi, {no_pesanan}', $items->firstWhere('title', 'Salam chat')['text']);
        $this->assertNull($items->firstWhere('title', 'Khusus refund'));
        // Bawaan seeder: tidak boleh menyisakan variabel yang belum terisi.
        $this->assertSame('Ada lagi yang bisa kami bantu, Kak Budi?', $items->firstWhere('title', 'Chat: masih ada yang bisa dibantu')['text']);
        $this->assertEmpty($items->filter(fn (array $item) => str_starts_with($item['title'], 'Chat: ') && str_contains($item['text'], '{')));
        $this->actingAs($this->staff('warehouse'))->getJson("{$url}/templates")->assertForbidden();
    }

    public function test_cs_sends_an_order_of_the_member_including_guest_orders_with_a_verified_contact(): void
    {
        $member = User::factory()->create(['name' => 'Ibu Wati', 'email' => 'wati@example.com', 'email_verified_at' => now()]);
        $own = $this->order(['user_id' => $member->id]);
        $asGuest = $this->order(['customer_email' => 'wati@example.com']);
        $other = $this->order();
        $this->actingAs($member)->postJson('/api/v1/support-chat', ['topic' => 'other'])->assertCreated();
        $this->postJson('/api/v1/support-chat/messages', ['body' => 'Halo'])->assertCreated();
        $id = SupportChat::sole()->public_id;

        $this->admin('GET', "/{$id}/suggestions")->assertNotFound();
        $this->admin('GET', "/{$id}")->assertOk();
        $help = $this->admin('GET', "/{$id}/suggestions")->assertOk()->json('data');
        $this->assertTrue($help['proven']);
        $this->assertSame([$asGuest->order_number, $own->order_number], array_column($help['orders'], 'order_number'));
        $this->assertSame(['greet'], array_column($help['replies'], 'key'));

        $this->admin('POST', "/{$id}/order-card", ['order_number' => $other->order_number])->assertUnprocessable();
        $this->admin('POST', "/{$id}/order-card", ['order_number' => $own->order_number], $this->staff('store-admin'))->assertForbidden();
        $this->admin('POST', "/{$id}/order-card", ['order_number' => $own->order_number])->assertCreated();
        $this->assertSame($own->id, SupportChat::sole()->order_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chat.order_sent']);
        $this->assertSame(['status'], array_column($this->admin('GET', "/{$id}/suggestions")->json('data.replies'), 'key'));

        $card = collect($this->actingAs($member)->getJson('/api/v1/support-chat')->json('data.messages'))->firstWhere('type', 'order');
        $this->assertStringContainsString($own->order_number, $card['body']);
        $this->assertSame("/pesanan/{$own->public_ref}", $card['url']);

        // Email yang belum diverifikasi tidak membuka pesanan tamu.
        $member->forceFill(['email_verified_at' => null])->save();
        $this->assertSame([$own->order_number], array_column($this->admin('GET', "/{$id}/suggestions")->json('data.orders'), 'order_number'));
    }

    public function test_a_guest_gets_order_numbers_only_after_naming_one_with_the_same_contact(): void
    {
        $first = $this->order();
        $second = $this->order();
        $other = $this->order(['customer_email' => 'lain@example.com', 'customer_phone' => '+6289999999999']);
        $token = $this->guest();
        $this->say($token, "Pesanan saya {$other->order_number}")->assertCreated();
        $id = SupportChat::sole()->public_id;
        $this->admin('GET', "/{$id}")->assertOk();

        $help = $this->admin('GET', "/{$id}/suggestions")->json('data');
        $this->assertFalse($help['proven']);
        $this->assertCount(2, $help['orders']);
        $this->assertContains('askOrder', array_column($help['replies'], 'key'));
        // CS juga belum boleh menyambungkannya: form refund akan membocorkan nomornya.
        $this->admin('POST', "/{$id}/order", ['order_number' => $first->order_number])->assertUnprocessable();
        $this->admin('POST', "/{$id}/refund-form")->assertUnprocessable();
        $this->assertStringNotContainsString($first->order_number, $this->read($token)->getContent());
        $this->admin('POST', "/{$id}/order-card", ['order_number' => $second->order_number])->assertUnprocessable();

        $this->say($token, "Maaf, {$first->order_number}")->assertCreated();
        $this->admin('POST', "/{$id}/order-card", ['order_number' => $second->order_number])->assertCreated();
        $card = collect($this->read($token)->json('data.messages'))->firstWhere('type', 'order');
        $this->assertStringContainsString("/pesanan/{$second->public_ref}/buka", $card['url']);
    }

    public function test_cs_sends_a_product_card_that_follows_the_catalog(): void
    {
        $product = Product::create(['name' => 'Nastar Uji', 'name_en' => 'Test Nastar', 'slug' => 'nastar-uji', 'is_published' => true]);
        $variant = $product->variants()->create(['sku' => 'NAS-UJI-01', 'name' => 'Standar', 'price' => 50000, 'weight_gram' => 500, 'is_active' => true]);
        $token = $this->guest();
        $this->say($token, 'Ada nastar?')->assertCreated();
        $url = '/'.SupportChat::sole()->public_id.'/product-card';
        $card = fn () => collect($this->read($token)->json('data.messages'))->firstWhere('type', 'product');

        $this->admin('POST', $url, ['sku' => 'TIDAK-ADA'])->assertUnprocessable();
        $this->admin('POST', $url, ['sku' => $variant->sku], $this->staff('store-admin'))->assertForbidden();
        $this->admin('POST', $url, ['sku' => $variant->sku])->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['action' => 'chat.product_sent']);
        $this->assertSame('/produk/nas-uji-01', $card()['url']);
        $this->assertSame(['Nastar Uji', 50000, false], [$card()['product']['name'], $card()['product']['price'], $card()['product']['in_stock']]);

        // Harga baru langsung tampil; produk yang diturunkan tidak lagi punya tautan.
        $variant->update(['price' => 60000]);
        $this->newRequest();
        $this->assertSame(60000, $card()['product']['price']);
        $product->update(['is_published' => false]);
        $this->newRequest();
        $this->assertNull($card()['url']);
        $this->assertNull($card()['product']);
        $this->assertSame('Produk ini sudah tidak dijual di website.', $card()['body']);
    }

    /** Tes memakai ulang controller antar-permintaan, jadi katalog yang tersimpan di dalamnya dibuang dulu. */
    private function newRequest(): void
    {
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }
    }
}
