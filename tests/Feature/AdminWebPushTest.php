<?php

namespace Tests\Feature;

use App\Jobs\SendStaffWebPush;
use App\Models\PushSubscription;
use App\Models\Setting;
use App\Models\SupportChat;
use App\Models\User;
use App\Notifications\StaffEvent;
use App\Notifications\SystemAlert;
use App\Services\StaffNotifier;
use App\Services\SupportChatService;
use App\Services\WebPushService;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Mockery;
use Tests\TestCase;

/** D-202: Web Push aplikasi admin. Klien WebPush dipalsukan, jadi tidak ada panggilan ke layanan push sungguhan. */
class AdminWebPushTest extends TestCase
{
    use RefreshDatabase;

    private const FCM = 'https://fcm.googleapis.com/fcm/send/abc123';

    /** @var list<array{endpoint: string, payload: array<string, mixed>}> */
    private array $sent = [];

    /** @var array<string, int> status HTTP palsu per endpoint */
    private array $status = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        config(['services.webpush.public_key' => 'BPublicKeyForTests', 'services.webpush.private_key' => 'private-key-for-tests']);

        $client = Mockery::mock(WebPush::class);
        $queued = [];
        $client->shouldReceive('queueNotification')->andReturnUsing(function (Subscription $sub, string $payload) use (&$queued) {
            $queued[] = [$sub->getEndpoint(), json_decode($payload, true)];
        });
        $client->shouldReceive('flush')->andReturnUsing(function () use (&$queued) {
            $batch = $queued;
            $queued = [];
            foreach ($batch as [$endpoint, $payload]) {
                $this->sent[] = ['endpoint' => $endpoint, 'payload' => $payload];
                $status = $this->status[$endpoint] ?? 201;
                yield new MessageSentReport(new Request('POST', $endpoint), new Response($status), $status < 300);
            }
        });
        $this->app->instance(WebPush::class, $client);
    }

    private function staff(string $role = 'store-admin'): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function turnOn(): void
    {
        Setting::where('key', 'push.admin_enabled')->update(['value' => '1']);
    }

    /** @return array<string, mixed> */
    private function body(string $endpoint = self::FCM): array
    {
        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM', 'auth' => 'tBHItJI5svbpez7KI4CCXg']];
    }

    private function subscribe(User $user, string $endpoint = self::FCM): void
    {
        $this->actingAs($user)->postJson('/api/v1/admin/push/subscriptions', $this->body($endpoint))->assertOk();
    }

    public function test_switch_is_off_by_default_and_blocks_subscribing(): void
    {
        $this->assertSame('0', Setting::where('key', 'push.admin_enabled')->value('value'));
        $user = $this->staff();

        $this->actingAs($user)->getJson('/api/v1/admin/push')->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.public_key', null);
        $this->actingAs($user)->postJson('/api/v1/admin/push/subscriptions', $this->body())->assertNotFound();
        $this->assertSame(0, PushSubscription::count());
    }

    public function test_missing_vapid_keys_keep_push_disabled_even_with_switch_on(): void
    {
        $this->turnOn();
        config(['services.webpush.private_key' => null]);

        $this->actingAs($this->staff())->getJson('/api/v1/admin/push')->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_staff_can_subscribe_and_keys_are_stored_encrypted(): void
    {
        $this->turnOn();
        $user = $this->staff();

        $this->actingAs($user)->getJson('/api/v1/admin/push')->assertJsonPath('data.enabled', true)->assertJsonPath('data.public_key', 'BPublicKeyForTests');
        $this->subscribe($user);
        $this->subscribe($user); // sama perangkat: tidak dobel

        $this->assertSame(1, $user->pushSubscriptions()->count());
        $raw = DB::table('push_subscriptions')->first();
        $this->assertNotSame('tBHItJI5svbpez7KI4CCXg', $raw->auth_token);
        $this->assertSame('tBHItJI5svbpez7KI4CCXg', PushSubscription::first()->auth_token);
    }

    public function test_unknown_push_hosts_are_rejected(): void
    {
        $this->turnOn();
        $user = $this->staff();

        foreach (['http://fcm.googleapis.com/x', 'https://evil.example.com/push', 'https://fcm.googleapis.com.evil.com/x', 'https://127.0.0.1/x', 'https://fcm.googleapis.com:8443/x'] as $endpoint) {
            $this->actingAs($user)->postJson('/api/v1/admin/push/subscriptions', $this->body($endpoint))->assertStatus(422);
        }
        $this->assertSame(0, PushSubscription::count());

        $this->assertTrue(WebPushService::allowedEndpoint('https://web.push.apple.com/abc'));
        $this->assertTrue(WebPushService::allowedEndpoint('https://updates.push.services.mozilla.com/wpush/v2/abc'));
        $this->assertTrue(WebPushService::allowedEndpoint('https://wns2-sg2p.notify.windows.com/w/?token=abc'));
    }

    public function test_customers_cannot_use_push_endpoints(): void
    {
        $this->turnOn();
        $customer = User::factory()->create();

        $this->actingAs($customer)->getJson('/api/v1/admin/push')->assertForbidden();
        $this->actingAs($customer)->postJson('/api/v1/admin/push/subscriptions', $this->body())->assertForbidden();
    }

    public function test_staff_cannot_remove_another_accounts_subscription(): void
    {
        $this->turnOn();
        $owner = $this->staff();
        $this->subscribe($owner);

        $this->actingAs($this->staff('warehouse'))->deleteJson('/api/v1/admin/push/subscriptions', ['endpoint' => self::FCM])->assertOk();
        $this->assertSame(1, $owner->pushSubscriptions()->count());

        $this->actingAs($owner)->deleteJson('/api/v1/admin/push/subscriptions', ['endpoint' => self::FCM])->assertOk();
        $this->assertSame(0, PushSubscription::count());
    }

    public function test_shared_device_moves_to_the_account_that_subscribed_last(): void
    {
        $this->turnOn();
        $first = $this->staff();
        $second = $this->staff('warehouse');
        $this->subscribe($first);
        $this->subscribe($second);

        $this->assertSame(0, $first->pushSubscriptions()->count());
        $this->assertSame(1, $second->pushSubscriptions()->count());
    }

    public function test_staff_event_is_pushed_with_title_only(): void
    {
        $this->turnOn();
        $user = $this->staff();
        $this->subscribe($user);

        app(StaffNotifier::class)->toUser($user, new StaffEvent('payment_late', 'order', 'TF-1', 'Pembayaran masuk untuk pesanan TF-1', 'Budi Santoso'));

        $this->assertCount(1, $this->sent);
        $payload = $this->sent[0]['payload'];
        $this->assertSame('Tuffero Admin', $payload['title']);
        $this->assertSame('Pembayaran masuk untuk pesanan TF-1', $payload['body']);
        $this->assertSame('payment_late', $payload['tag']);
        $this->assertSame($user->notifications()->first()->id, $payload['notification_id']);
        $this->assertStringNotContainsString('Budi', json_encode($payload));
        $this->assertNotNull(PushSubscription::first()->last_used_at);
    }

    public function test_customer_name_in_a_chat_title_stays_in_the_bell_and_off_the_lock_screen(): void
    {
        $this->turnOn();
        $user = $this->staff('customer-service');
        $this->subscribe($user);

        $this->app->make(SupportChatService::class)->fromCustomer(SupportChat::create(['guest_name' => 'Budi Santoso', 'locale' => 'id', 'status' => SupportChat::OPEN, 'last_message_at' => now()]), 'Halo');

        $this->assertSame('Pesan chat baru dari Budi Santoso', $user->notifications()->sole()->data['title']);
        $this->assertSame('Pesan chat baru dari pelanggan', $this->sent[0]['payload']['body']);
        $this->assertStringNotContainsString('Budi', json_encode($this->sent));
    }

    public function test_muted_events_are_not_pushed(): void
    {
        $this->turnOn();
        $user = $this->staff();
        $this->subscribe($user);
        $user->forceFill(['notification_muted' => ['low_stock']])->save();

        app(StaffNotifier::class)->toRoles(['store-admin'], new StaffEvent('low_stock', 'stock', 'SKU-1', 'Stok menipis'));

        $this->assertSame([], $this->sent);
    }

    public function test_nothing_is_pushed_when_switch_is_off_or_account_inactive(): void
    {
        $this->turnOn();
        $user = $this->staff();
        $this->subscribe($user);

        Setting::where('key', 'push.admin_enabled')->update(['value' => '0']);
        app(StaffNotifier::class)->toUser($user, new StaffEvent('order_paid', 'order', 'TF-2', 'Pesanan baru dibayar'));
        $this->assertSame([], $this->sent);

        $this->turnOn();
        $user->forceFill(['is_active' => false])->save();
        $this->assertSame(0, app(WebPushService::class)->send($user, ['title' => 'x', 'body' => 'y']));
        $this->assertSame([], $this->sent);
    }

    public function test_rolled_back_transaction_does_not_push(): void
    {
        $this->turnOn();
        $user = $this->staff();
        $this->subscribe($user);

        try {
            DB::transaction(function () use ($user) {
                app(StaffNotifier::class)->toUser($user, new StaffEvent('order_paid', 'order', 'TF-3', 'Pesanan baru dibayar'));
                throw new \RuntimeException('batal');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->sent);
        $this->assertSame(0, $user->notifications()->count());
    }

    public function test_push_runs_on_the_queue(): void
    {
        $this->turnOn();
        $user = $this->staff();
        $this->subscribe($user);
        Queue::fake();

        app(StaffNotifier::class)->toUser($user, new StaffEvent('order_paid', 'order', 'TF-4', 'Pesanan baru dibayar'));

        Queue::assertPushed(SendStaffWebPush::class, fn (SendStaffWebPush $job) => $job->userId === $user->id && ! isset($job->payload['excerpt']));
        $this->assertSame([], $this->sent);
    }

    public function test_expired_subscriptions_are_removed(): void
    {
        $this->turnOn();
        $user = $this->staff();
        $this->subscribe($user);
        $this->status[self::FCM] = 410;

        app(StaffNotifier::class)->toUser($user, new StaffEvent('order_paid', 'order', 'TF-5', 'Pesanan baru dibayar'));

        $this->assertSame(0, PushSubscription::count());
    }

    public function test_test_push_goes_to_own_devices_only(): void
    {
        $this->turnOn();
        $user = $this->staff();
        $other = $this->staff('warehouse');

        $this->actingAs($user)->postJson('/api/v1/admin/push/test')->assertStatus(422);

        $this->subscribe($user);
        $this->subscribe($other, 'https://fcm.googleapis.com/fcm/send/other');
        $this->actingAs($user)->postJson('/api/v1/admin/push/test')->assertOk();

        $this->assertSame([self::FCM], array_column($this->sent, 'endpoint'));
    }

    public function test_mark_read_returns_kind_and_label_for_push_clicks(): void
    {
        $user = $this->staff();
        app(StaffNotifier::class)->toUser($user, new StaffEvent('order_paid', 'order', 'TF-6', 'Pesanan baru dibayar'));
        $id = $user->notifications()->first()->id;

        $this->actingAs($user)->postJson("/api/v1/admin/notifications/{$id}/read")->assertOk()
            ->assertJsonPath('data.kind', 'order')->assertJsonPath('data.label', 'TF-6');
        $this->actingAs($this->staff('warehouse'))->postJson("/api/v1/admin/notifications/{$id}/read")->assertNotFound();
    }

    public function test_bell_list_reports_kind_of_newest_unread_for_the_chime(): void
    {
        $user = $this->staff();
        $this->actingAs($user)->getJson('/api/v1/admin/notifications')->assertOk()->assertJsonPath('data.latest_unread', null);

        app(StaffNotifier::class)->toUser($user, new StaffEvent('order_paid', 'order', 'TF-7', 'Pesanan baru dibayar'));
        $this->travel(1)->seconds();
        app(StaffNotifier::class)->toUser($user, new StaffEvent('studio_video_update', 'studio', 'Video A', 'Preview siap'));

        $this->actingAs($user)->getJson('/api/v1/admin/notifications')->assertOk()
            ->assertJsonPath('data.latest_unread.id', $user->unreadNotifications()->firstOrFail()->id)
            ->assertJsonPath('data.latest_unread.kind', 'studio')
            ->assertJsonPath('data.latest_unread.event', 'studio_video_update');
    }

    public function test_bell_list_carries_every_unread_notification_so_each_one_can_ring(): void
    {
        $user = $this->staff();
        // Detik yang sama: dulu lonceng hanya melihat satu yang terbaru, sisanya tidak pernah berbunyi (D-268).
        $this->freezeTime();
        app(StaffNotifier::class)->toUser($user, new StaffEvent('refund_submitted', 'refund', 'RF-1', 'Pengajuan refund'));
        app(StaffNotifier::class)->toUser($user, new StaffEvent('low_stock', 'stock', 'SKU-1', 'Stok menipis'));
        $user->notifications()->create(['id' => (string) Str::uuid(), 'type' => StaffEvent::class, 'data' => ['kind' => 'order'], 'read_at' => now()]);

        $recent = $this->actingAs($user)->getJson('/api/v1/admin/notifications')->assertOk()->json('data.recent_unread');
        $this->assertEqualsCanonicalizing(['refund_submitted', 'low_stock'], array_column($recent, 'event'));
        $this->assertSame(['id', 'created_at', 'kind', 'event'], array_keys($recent[0]));
    }

    public function test_only_unread_system_problems_repeat_the_alarm(): void
    {
        $user = $this->staff();
        app(StaffNotifier::class)->toUser($user, new StaffEvent('order_paid', 'order', 'TF-8', 'Pesanan baru dibayar'));
        app(StaffNotifier::class)->toUser($user, new StaffEvent('login_new_device', 'security', 'Chrome', 'Masuk dari perangkat baru'));
        $user->notify(new SystemAlert([['key' => 'disk', 'label' => 'Disk', 'status' => 'error', 'detail' => 'Penuh']]));

        $this->actingAs($user)->getJson('/api/v1/admin/notifications')->assertOk()->assertJsonPath('data.unread_count', 3)->assertJsonPath('data.unread_alerts', 1);

        $this->actingAs($user)->postJson('/api/v1/admin/notifications/read')->assertOk();
        $this->actingAs($user)->getJson('/api/v1/admin/notifications')->assertJsonPath('data.unread_alerts', 0);
    }

    public function test_service_worker_is_served_from_admin_scope_without_cache(): void
    {
        $this->get('/admin/sw')->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
            ->assertHeader('Cache-Control', 'no-cache, public');
    }

    public function test_only_the_newest_devices_are_kept(): void
    {
        $this->turnOn();
        $user = $this->staff();
        for ($i = 0; $i <= WebPushService::MAX_DEVICES; $i++) {
            $this->travel(1)->seconds();
            $this->subscribe($user, self::FCM.$i);
        }

        $this->assertSame(WebPushService::MAX_DEVICES, $user->pushSubscriptions()->count());
        $this->assertFalse($user->pushSubscriptions()->where('endpoint_hash', PushSubscription::hashEndpoint(self::FCM.'0'))->exists());
    }
}
