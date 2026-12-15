<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountCompletion;
use App\Services\Auth\AppleSignIn;
use App\Services\Auth\IdTokenVerifier;
use App\Services\Auth\SocialAccountService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Masuk pelanggan dari aplikasi toko dengan login native (D-224). Google menolak OAuth di dalam WebView, jadi aplikasi memakai
 * SDK Google atau Apple di HP lalu mengirim ID token ke sini. Hasilnya sesi toko biasa (cookie D-207), sama seperti /masuk.
 *
 * Alurnya: POST /nonce (nonce acak disimpan di sesi, 10 menit, sekali pakai) -> SDK diberi nonce itu -> POST /google atau /apple
 * dengan ID token. Server memeriksa tanda tangan, penerbit, audience, masa berlaku, nonce, dan email terverifikasi.
 */
class AppAuthController extends Controller
{
    use ApiResponse;

    private const NONCE = 'app_auth_nonce';

    public function __construct(private IdTokenVerifier $verifier, private SocialAccountService $accounts, private AccountCompletion $completion) {}

    public function nonce(Request $request): JsonResponse
    {
        $nonce = Str::random(40);
        $request->session()->put(self::NONCE, ['value' => $nonce, 'expires_at' => now()->addMinutes(10)->getTimestamp()]);

        return $this->success('Nonce created.', ['nonce' => $nonce]);
    }

    public function google(Request $request): JsonResponse
    {
        $data = $request->validate(['id_token' => ['required', 'string', 'max:4096']]);
        $nonce = $this->pullNonce($request);
        $audiences = [config('services.google.client_id'), config('services.mobile_app.google_ios_client_id')];

        $claims = $nonce ? $this->verifier->verify($data['id_token'], IdTokenVerifier::GOOGLE, $audiences, $nonce) : null;

        if (! $claims || ! IdTokenVerifier::truthy($claims['email_verified'] ?? false) || blank($claims['email'] ?? null)) {
            return $this->failed();
        }

        return $this->login($request, $this->accounts->resolve('google', (string) $claims['sub'], (string) $claims['email'], $claims['name'] ?? null));
    }

    public function apple(Request $request, AppleSignIn $apple): JsonResponse
    {
        if (! AppleSignIn::enabled()) {
            return $this->failed();
        }

        $data = $request->validate([
            'id_token' => ['required', 'string', 'max:4096'],
            'authorization_code' => ['nullable', 'string', 'max:512'],
            // Apple hanya mengirim nama pada otorisasi pertama, lewat SDK di HP, bukan di token.
            'name' => ['nullable', 'string', 'max:100'],
        ]);
        $nonce = $this->pullNonce($request);
        $claims = $nonce ? $this->verifier->verify($data['id_token'], IdTokenVerifier::APPLE, [config('services.mobile_app.ios_bundle_id')], $nonce) : null;

        if (! $claims || ! IdTokenVerifier::truthy($claims['email_verified'] ?? false) || blank($claims['email'] ?? null)) {
            return $this->failed();
        }

        $user = $this->accounts->resolve('apple', (string) $claims['sub'], (string) $claims['email'], $data['name'] ?? null);

        if ($user && filled($data['authorization_code'] ?? null) && ($token = $apple->refreshToken($data['authorization_code']))) {
            $user->forceFill(['apple_refresh_token' => $token])->save();
        }

        return $this->login($request, $user);
    }

    private function login(Request $request, ?User $user): JsonResponse
    {
        if (! $user) {
            return $this->failed();
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return $this->success('Login successful.', ['redirect' => $this->completion->destinationAfterLogin($user, $request)]);
    }

    private function pullNonce(Request $request): ?string
    {
        $stored = $request->session()->pull(self::NONCE);

        return is_array($stored) && ($stored['expires_at'] ?? 0) >= now()->getTimestamp() ? (string) $stored['value'] : null;
    }

    /** Satu jawaban untuk semua kegagalan, supaya tidak membocorkan apakah email terdaftar atau milik staf. */
    private function failed(): JsonResponse
    {
        return $this->error('Sign in failed.', [], 401);
    }
}
