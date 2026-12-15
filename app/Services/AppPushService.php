<?php

namespace App\Services;

use App\Models\AppDevice;
use App\Models\Setting;
use App\Models\User;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notifikasi push aplikasi toko Android dan iPhone lewat Firebase Cloud Messaging HTTP v1 (D-224). APNs berjalan di belakang FCM
 * (kunci APNs diunggah ke Firebase), jadi server hanya memegang akun layanan Firebase (`FIREBASE_CREDENTIALS`, di luar repo).
 *
 * Isi push selalu disusun server dari teks `customer_mail` (judul berisi nomor pesanan atau pengajuan saja, tanpa alamat atau
 * barang) dan satu path toko dari daftar izin; tidak ada isi yang berasal dari browser. Saklar `push.store_enabled` bawaan mati.
 */
class AppPushService
{
    /** Path yang boleh dibuka dari notifikasi. */
    public const PATHS = ['/akun/pesanan', '/akun', '/promo', '/voucher', '/'];

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function configured(): bool
    {
        $path = (string) config('services.mobile_app.fcm_credentials');

        return filled(config('services.mobile_app.fcm_project_id')) && $path !== '' && is_readable($path);
    }

    public function enabled(): bool
    {
        return Setting::where('key', 'push.store_enabled')->value('value') === '1' && $this->configured();
    }

    /**
     * Kirim satu kabar ke semua pemasangan aplikasi milik member. Token yang ditolak FCM (UNREGISTERED, token tidak sah) dihapus.
     *
     * @param  array<string, string>  $params  pengganti :order dan :ref di judul
     * @return int jumlah perangkat yang berhasil
     */
    public function send(User $user, string $message, array $params, string $path, bool $promo = false): int
    {
        if (! $this->enabled() || ! $user->is_active || $user->roles()->exists() || ! in_array($path, self::PATHS, true)) {
            return 0;
        }

        $devices = $user->appDevices()->when($promo, fn ($q) => $q->where('promo_opt_in', true))->get();
        $sent = 0;

        foreach ($devices as $device) {
            $locale = in_array($device->locale, ['id', 'en'], true) ? $device->locale : 'id';
            $title = trans("customer_mail.messages.{$message}.subject", $params, $locale);
            if ($title === "customer_mail.messages.{$message}.subject") {
                continue; // Pesan tanpa teks tidak dikirim.
            }

            $sent += (int) $this->deliver($device, $title, trans('customer_mail.push_body', [], $locale), $path);
        }

        return $sent;
    }

    private function deliver(AppDevice $device, string $title, string $body, string $path): bool
    {
        try {
            $response = Http::withToken($this->accessToken())->timeout(8)
                ->post('https://fcm.googleapis.com/v1/projects/'.config('services.mobile_app.fcm_project_id').'/messages:send', ['message' => [
                    'fid' => $device->token, // Firebase Installation ID; field `token` FCM v1 sudah usang.
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => ['path' => $path],
                    'android' => ['priority' => 'high', 'notification' => ['channel_id' => 'orders']],
                    'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
                ]]);
        } catch (Throwable $e) {
            Log::warning('App push failed', ['device' => $device->id, 'error' => $e::class]);

            return false;
        }

        if ($response->successful()) {
            $device->forceFill(['last_seen_at' => now()])->save();

            return true;
        }

        $code = $response->json('error.details.0.errorCode') ?? $response->json('error.status');
        if ($response->status() === 404 || in_array($code, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
            $device->delete();
        } else {
            Log::warning('App push rejected', ['device' => $device->id, 'status' => $response->status(), 'code' => $code]);
        }

        return false;
    }

    /** Token akses OAuth akun layanan, disimpan 50 menit (berlaku 60). */
    private function accessToken(): string
    {
        return Cache::remember('fcm-access-token', now()->addMinutes(50), function () {
            $credentials = new ServiceAccountCredentials(self::SCOPE, (string) config('services.mobile_app.fcm_credentials'));

            return (string) ($credentials->fetchAuthToken()['access_token'] ?? '');
        });
    }
}
