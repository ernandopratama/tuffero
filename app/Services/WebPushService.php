<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\Setting;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Web Push aplikasi Tuffero Admin (D-202). Saklar `push.admin_enabled` (bawaan mati) dan kunci VAPID di .env harus ada.
 * Isi push hanya judul notifikasi, tanpa ringkasan, karena tampil di layar kunci HP (D-202 §7 butir 2).
 */
class WebPushService
{
    /**
     * Host layanan push browser yang diterima (Chrome/Edge lewat FCM, Firefox, Safari/iOS, Edge lama lewat WNS).
     * Server hanya mengirim ke host ini, jadi endpoint dari browser tidak bisa dipakai untuk menyuruh server memanggil alamat lain (SSRF).
     */
    private const HOSTS = ['fcm.googleapis.com', '*.push.services.mozilla.com', '*.push.apple.com', '*.notify.windows.com'];

    /** Batas perangkat per akun; langganan tertua dihapus saat batas terlewati. */
    public const MAX_DEVICES = 10;

    public function configured(): bool
    {
        return filled(config('services.webpush.public_key')) && filled(config('services.webpush.private_key'));
    }

    public function enabled(): bool
    {
        return $this->configured() && Setting::where('key', 'push.admin_enabled')->value('value') === '1';
    }

    public static function allowedEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user'])) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');

        foreach (self::HOSTS as $pattern) {
            if (str_starts_with($pattern, '*.') ? str_ends_with($host, substr($pattern, 1)) : $host === $pattern) {
                return true;
            }
        }

        return false;
    }

    /** Simpan atau pindahkan langganan perangkat ini ke akun yang sedang masuk (HP bisa dipakai bergantian). */
    public function subscribe(User $user, string $endpoint, string $publicKey, string $authToken, ?string $userAgent): PushSubscription
    {
        $hash = PushSubscription::hashEndpoint($endpoint);
        $subscription = PushSubscription::where('endpoint_hash', $hash)->first() ?? new PushSubscription;
        $subscription->forceFill([
            'endpoint_hash' => $hash,
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'public_key' => $publicKey,
            'auth_token' => $authToken,
            'user_agent' => $userAgent ? mb_substr($userAgent, 0, 255) : null,
        ])->save();

        $user->pushSubscriptions()->latest('updated_at')->latest('id')->skip(self::MAX_DEVICES)->take(PHP_INT_MAX)->get()->each->delete();

        return $subscription;
    }

    public function unsubscribe(User $user, string $endpoint): void
    {
        $user->pushSubscriptions()->where('endpoint_hash', PushSubscription::hashEndpoint($endpoint))->delete();
    }

    /**
     * Kirim ke semua perangkat akun ini. Langganan yang ditolak layanan push (404/410) dihapus.
     *
     * @param  array{title: string, body: string, notification_id?: string, tag?: string}  $payload
     * @return int jumlah perangkat yang berhasil
     */
    public function send(User $user, array $payload): int
    {
        if (! $this->enabled() || ! $user->is_active || ! $user->roles()->exists()) {
            return 0;
        }

        $subscriptions = $user->pushSubscriptions()->get();
        if ($subscriptions->isEmpty()) {
            return 0;
        }

        $push = $this->client();
        $byHash = [];
        foreach ($subscriptions as $subscription) {
            if (! self::allowedEndpoint($subscription->endpoint)) {
                $subscription->delete();

                continue;
            }
            $byHash[$subscription->endpoint_hash] = $subscription;
            $push->queueNotification(Subscription::create([
                'endpoint' => $subscription->endpoint,
                'publicKey' => $subscription->public_key,
                'authToken' => $subscription->auth_token,
                'contentEncoding' => 'aes128gcm',
            ]), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), ['TTL' => 86400, 'urgency' => 'high']);
        }

        $sent = 0;
        foreach ($push->flush() as $report) {
            $subscription = $byHash[PushSubscription::hashEndpoint($report->getEndpoint())] ?? null;
            if ($report->isSuccess()) {
                $sent++;
                $subscription?->forceFill(['last_used_at' => now()])->save();
            } elseif ($report->isSubscriptionExpired()) {
                $subscription?->delete();
            }
        }

        return $sent;
    }

    private function client(): WebPush
    {
        // Tes mengikat WebPush tiruan di container; tanpa itu klien sungguhan dibuat dengan Guzzle (tanpa auto-discovery).
        if (app()->bound(WebPush::class)) {
            return app(WebPush::class);
        }

        $factory = new HttpFactory;

        return new WebPush(
            ['VAPID' => [
                'subject' => config('services.webpush.subject'),
                'publicKey' => config('services.webpush.public_key'),
                'privateKey' => config('services.webpush.private_key'),
            ]],
            [],
            new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false, 'http_errors' => false]),
            $factory,
            $factory,
        );
    }
}
