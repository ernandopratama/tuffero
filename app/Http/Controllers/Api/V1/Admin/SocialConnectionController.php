<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\SocialConnection;
use App\Services\Social\SocialConnectionService;
use App\Services\Social\SocialPlatformException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Hubungkan atau putuskan akun Instagram dan TikTok Tuffero lewat OAuth resmi (OQ-31, D-216). Hanya Super Admin
 * (`settings.manage`) dengan MFA. `connect` dan `callback` adalah navigasi halaman penuh, bukan panggilan XHR.
 */
class SocialConnectionController extends Controller
{
    private const RETURN_TO = '/admin/performa-akun';

    private const STATE_KEY = 'social_oauth_state';

    public function __construct(private SocialConnectionService $connections) {}

    public function index(): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'Social connections retrieved.', 'data' => $this->connections->status()]);
    }

    /** Semua video TikTok akun dengan angka terakhir dan draf yang cocok (D-254), untuk Performa Konten. */
    public function videos(Request $request): JsonResponse
    {
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'in:7,30,90']])['days'] ?? 30);

        return response()->json(['success' => true, 'message' => 'Videos retrieved.', 'data' => $this->connections->tiktokVideoOverview($days)]);
    }

    public function connect(Request $request, string $platform): RedirectResponse
    {
        $client = $this->connections->client($platform);
        if (! $client->configured()) {
            return redirect(self::RETURN_TO.'?sosial=belum-diatur&platform='.$platform);
        }

        $state = $this->connections->newState();
        $request->session()->put(self::STATE_KEY, ['platform' => $platform, 'state' => $state, 'user' => $request->user()->id, 'expires' => now()->addMinutes(10)->timestamp]);

        return redirect()->away($client->authorizeUrl($state, $this->connections->redirectUri($platform)));
    }

    public function callback(Request $request, string $platform): RedirectResponse
    {
        // State sekali pakai: mencegah CSRF login dan kode OAuth yang disisipkan dari luar.
        $saved = $request->session()->pull(self::STATE_KEY);
        $valid = is_array($saved)
            && $saved['platform'] === $platform
            && $saved['user'] === $request->user()->id
            && $saved['expires'] >= now()->timestamp
            && hash_equals($saved['state'], (string) $request->query('state'));

        if (! $valid || $request->has('error') || ! is_string($request->query('code')) || $request->query('code') === '') {
            return redirect(self::RETURN_TO.'?sosial=gagal&platform='.$platform);
        }

        try {
            $this->connections->connect($platform, $request->query('code'), $request->user());
        } catch (SocialPlatformException $e) {
            report($e);

            return redirect(self::RETURN_TO.'?sosial=gagal&platform='.$platform);
        }

        return redirect(self::RETURN_TO.'?sosial=terhubung&platform='.$platform);
    }

    public function destroy(Request $request, string $platform): JsonResponse
    {
        $connection = SocialConnection::query()->where('platform', $platform)->firstOrFail();
        $this->connections->disconnect($connection, $request->user());

        return response()->json(['success' => true, 'message' => 'Akun diputuskan.', 'data' => null]);
    }
}
