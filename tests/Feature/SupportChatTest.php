<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Store\SupportChatController;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\ReplyTemplate;
use App\Models\Setting;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ConnectionChannels;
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

    public function test_writing_after_the_chat_ended_starts_a_new_one_and_keeps_the_history(): void
    {
        $token = $this->guest();
        $this->say($token, 'Pertama')->assertCreated();
        $first = SupportChat::sole();
        $this->admin('POST', "/{$first->public_id}/close")->assertOk();
        $this->admin('POST', "/{$first->public_id}/reply", ['body' => 'Terlambat'])->assertUnprocessable();
        $this->read($token)->assertJsonPath('data.status', 'closed');

        $state = $this->say($token, 'Kedua')->assertCreated()->assertJsonPath('data.status', 'open');
        $this->assertSame(2, SupportChat::count());
        $this->assertSame(['Pertama', 'Kedua'], collect($state->json('data.messages'))->where('sender', 'customer')->pluck('body')->values()->all());

        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withCookie(SupportChatController::COOKIE, $token)->postJson('/api/v1/support-chat/end')->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame('customer', SupportChat::latest('id')->first()->closed_by);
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

    public function test_refund_form_card_needs_a_complaint_and_opens_it(): void
    {
        $order = $this->order();
        $token = $this->guest();
        $this->say($token, "Pesanan {$order->order_number} rusak")->assertCreated();
        $chat = SupportChat::sole();

        $this->admin('POST', "/{$chat->public_id}/refund-form")->assertUnprocessable();
        $complaint = Complaint::create(['complaint_number' => 'KM2612-000001', 'order_id' => $order->id, 'status' => Complaint::WAITING, 'reason_type' => 'damaged', 'message' => 'Kemasan penyok saat tiba.', 'reported_at' => now(), 'due_at' => now()->addDay()]);
        $this->admin('POST', "/{$chat->public_id}/refund-form")->assertCreated();

        $this->assertSame(Complaint::OPENED, $complaint->fresh()->status);
        $card = collect($this->read($token)->json('data.messages'))->last();
        $this->assertSame(['refund_form', '/ajukan-refund?order='.$order->order_number], [$card['type'], $card['url']]);
        // Nomor dan kontak dari kartu langsung membuka langkah 3.
        $this->postJson('/api/v1/refunds/lookup', ['order_number' => $card['body'], 'contact' => $card['contact']])->assertOk()->assertJsonPath('data.complaint.status', 'opened');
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
}
