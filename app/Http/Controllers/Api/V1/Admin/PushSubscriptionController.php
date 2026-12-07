<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SendStaffWebPush;
use App\Services\WebPushService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Langganan Web Push perangkat staf (D-202). Rute ada di grup admin (sesi staf aktif), dan setiap kueri lewat
 * `$user->pushSubscriptions()`, jadi staf tidak bisa membaca atau menghapus langganan akun lain.
 */
class PushSubscriptionController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly WebPushService $push) {}

    /** Status untuk kartu Profil: saklar, kunci publik VAPID (memang publik), dan jumlah perangkat akun ini. */
    public function show(Request $request): JsonResponse
    {
        return $this->success('Push status retrieved.', [
            'enabled' => $this->push->enabled(),
            'public_key' => $this->push->enabled() ? config('services.webpush.public_key') : null,
            'devices' => $request->user()->pushSubscriptions()->count(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($this->push->enabled(), 404);

        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:1000', 'url:https'],
            'keys.p256dh' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9_-]+={0,2}$/'],
            'keys.auth' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+={0,2}$/'],
        ]);

        if (! WebPushService::allowedEndpoint($data['endpoint'])) {
            return $this->error('Layanan notifikasi browser ini tidak dikenal.', ['endpoint' => ['Layanan notifikasi browser ini tidak dikenal.']], 422);
        }

        $this->push->subscribe($request->user(), $data['endpoint'], $data['keys']['p256dh'], $data['keys']['auth'], $request->userAgent());

        return $this->success('Push subscription saved.', ['devices' => $request->user()->pushSubscriptions()->count()]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);
        $this->push->unsubscribe($request->user(), $data['endpoint']);

        return $this->success('Push subscription removed.', ['devices' => $request->user()->pushSubscriptions()->count()]);
    }

    /** Kirim notifikasi uji ke semua perangkat akun ini, lewat antrean seperti notifikasi sungguhan. */
    public function test(Request $request): JsonResponse
    {
        abort_unless($this->push->enabled(), 404);
        abort_unless($request->user()->pushSubscriptions()->exists(), 422, 'Belum ada perangkat yang aktif.');

        SendStaffWebPush::dispatch($request->user()->id, ['title' => 'Tuffero Admin', 'body' => 'Notifikasi uji: perangkat ini siap menerima notifikasi.', 'tag' => 'test']);

        return $this->success('Test push queued.');
    }
}
