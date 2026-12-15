<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\CheckoutRequest;
use App\Models\AuditLog;
use App\Models\LoginFailure;
use App\Models\User;
use App\Services\AccountCompletion;
use App\Services\AdminAccess;
use App\Services\DeviceService;
use App\Support\SessionArea;
use App\Support\SessionLimits;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    use ApiResponse;

    public function __construct(private DeviceService $devices, private AccountCompletion $completion) {}

    public function login(Request $request): JsonResponse
    {
        // Masuk dengan email atau username. Kolom `email` tetap diterima untuk klien lama (login toko mode dev).
        $request->merge(['login' => $request->input('login', $request->input('email'))]);
        $credentials = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required'],
        ]);
        $login = trim($credentials['login']);

        // Username tidak boleh memuat "@", jadi tidak ada tabrakan dengan email.
        // Pelanggan boleh masuk dengan nomor HP (disimpan +628..., sama seperti pendaftaran).
        $user = match (true) {
            str_contains($login, '@') => User::where('email', $login)->first(),
            (bool) preg_match('/^[+\d][\d\s-]{7,}$/', $login) => User::where('phone', CheckoutRequest::normalizePhone($login))->first(),
            default => User::where('username', mb_strtolower($login))->first(),
        };

        // D-207: /login hanya akun staf, /masuk hanya pelanggan. Jawabannya sama dengan kata sandi salah.
        if (! $user || ! Auth::validate(['email' => $user->email, 'password' => $credentials['password'], 'is_active' => true])
            || $user->roles()->exists() !== SessionArea::isAdmin($request)) {
            LoginFailure::record($login);

            return $this->error('The provided credentials do not match our records.', [], 401);
        }

        // D-185: staf (selain Super Admin) di luar IP atau jam yang diizinkan tidak bisa masuk. Pelanggan tidak terpengaruh.
        if ($reason = AdminAccess::denial($user, $request)) {
            return $this->error(AdminAccess::MESSAGE, ['access' => [$reason]], 403);
        }

        $request->session()->regenerate();

        if ($user->mfa_required) {
            $request->session()->put('mfa', [
                'pending_user_id' => $user->id,
                'pending_expires_at' => now()->addMinutes(5)->getTimestamp(),
            ]);

            return $this->success('Password verified.', [
                'mfa' => $user->mfa_totp_confirmed_at ? 'challenge' : 'setup',
            ]);
        }

        Auth::guard('web')->login($user);
        $this->devices->recordLogin($user, $request);

        return $this->success('Login successful.', [
            'user' => $user->accessProfile(),
            // Hanya dipakai halaman masuk toko: akun lengkap ke beranda, belum lengkap ke /akun.
            'redirect' => $this->completion->destinationAfterLogin($user, $request),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user instanceof User && $user->getRoleNames()->isNotEmpty()) {
            AuditLog::record('auth.logout', $user, actorId: $user->id);
        }

        // D-224: aplikasi toko menyertakan ID pemasangannya, jadi HP ini berhenti menerima push akun yang keluar.
        $installation = (string) $request->header('X-Tuffero-Installation');
        if ($user instanceof User && preg_match('/^[A-Za-z0-9-]{16,64}$/', $installation)) {
            $user->appDevices()->where('installation_id', $installation)->delete();
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->success('Logout successful.');
    }

    /**
     * D-205: sisa waktu sesi untuk peringatan di dashboard. GET tidak dihitung sebagai aktivitas (SessionLimits::isBackground);
     * POST ("Tetap masuk") dihitung, jadi memperpanjang batas tidak aktif. Batas maksimal sejak login tidak bisa diperpanjang.
     */
    public function session(Request $request): JsonResponse
    {
        $limits = $request->session()->get(SessionLimits::KEY);
        $now = now()->getTimestamp();
        $idleLeft = is_array($limits) ? $limits['idle'] * 60 - ($now - (int) $request->session()->get(SessionLimits::SEEN, $now)) : null;
        $maxLeft = is_array($limits) && $limits['max'] !== null ? $limits['max'] * 60 - ($now - (int) $limits['login_at']) : null;

        return $this->success('Session retrieved.', [
            'idle_minutes' => is_array($limits) ? $limits['idle'] : null,
            'idle_seconds_left' => $idleLeft === null ? null : max(0, $idleLeft),
            'max_seconds_left' => $maxLeft === null ? null : max(0, $maxLeft),
        ]);
    }

    public function user(Request $request): JsonResponse
    {
        return $this->success('User retrieved successfully.', [
            'user' => $request->user()->accessProfile(),
        ]);
    }
}
