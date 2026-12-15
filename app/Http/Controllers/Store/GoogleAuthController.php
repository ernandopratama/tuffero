<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Services\AccountCompletion;
use App\Services\Auth\SocialAccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;

/**
 * Masuk atau daftar pelanggan dengan Google (D-051). Hanya untuk pelanggan: akun staf tidak pernah bisa masuk lewat sini,
 * karena jalur ini tidak melewati langkah MFA mereka (D-030).
 */
class GoogleAuthController extends Controller
{
    public function __construct(private AccountCompletion $completion, private SocialAccountService $accounts) {}

    public function redirect(): SymfonyRedirect
    {
        if (! self::enabled()) {
            return redirect('/masuk?google=unavailable');
        }

        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        if (! self::enabled() || $request->has('error')) {
            return redirect('/masuk?google=failed');
        }

        try {
            $google = Socialite::driver('google')->user();
        } catch (\Throwable $e) {
            report($e);

            return redirect('/masuk?google=failed');
        }

        // Email wajib terverifikasi oleh Google; tanpa itu kita tidak boleh menautkannya ke akun mana pun.
        if (! $google->getEmail() || ($google->user['email_verified'] ?? false) !== true) {
            return redirect('/masuk?google=failed');
        }

        $user = $this->accounts->resolve('google', (string) $google->getId(), $google->getEmail(), $google->getName());

        if (! $user) {
            return redirect('/masuk?google=failed');
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect($this->completion->destinationAfterLogin($user, $request));
    }

    public static function enabled(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }
}
