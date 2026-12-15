<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppDevice;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Token push aplikasi toko (D-224), hanya untuk member yang sudah masuk (bukan staf). Aplikasi hanya mengirim token, platform, ID
 * pemasangan, versi, bahasa, dan pilihan promo; isi notifikasi selalu disusun server (AppPushService).
 */
class AppDeviceController extends Controller
{
    use ApiResponse;

    /** Batas pemasangan per akun; yang paling lama tidak aktif dihapus saat batas terlewati. */
    public const MAX_DEVICES = 10;

    public function upsert(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        $data = $request->validate([
            'installation_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{16,64}$/'],
            'platform' => ['required', Rule::in(AppDevice::PLATFORMS)],
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'app_version' => ['nullable', 'string', 'max:20', 'regex:/^[0-9A-Za-z.+-]+$/'],
            'locale' => ['nullable', Rule::in(['id', 'en'])],
            'promo_opt_in' => ['sometimes', 'boolean'],
        ]);

        $hash = AppDevice::hashToken($data['token']);
        // Token atau pemasangan yang sama berpindah ke akun yang sedang masuk (HP bisa dipakai bergantian).
        AppDevice::where('token_hash', $hash)->where('installation_id', '!=', $data['installation_id'])->delete();
        $device = AppDevice::where('installation_id', $data['installation_id'])->first() ?? new AppDevice;
        $moved = $device->exists && $device->user_id !== $user->id;

        $device->forceFill([
            'user_id' => $user->id,
            'installation_id' => $data['installation_id'],
            'platform' => $data['platform'],
            'token' => $data['token'],
            'token_hash' => $hash,
            'app_version' => $data['app_version'] ?? null,
            'locale' => $data['locale'] ?? 'id',
            // Pilihan promo tidak ikut pindah ke akun lain.
            'promo_opt_in' => $data['promo_opt_in'] ?? ($moved ? false : (bool) $device->promo_opt_in),
            'last_seen_at' => now(),
        ])->save();

        $user->appDevices()->latest('last_seen_at')->latest('id')->skip(self::MAX_DEVICES)->take(PHP_INT_MAX)->get()->each->delete();

        return $this->success('Device registered.', ['promo_opt_in' => $device->promo_opt_in]);
    }

    /** Dipanggil aplikasi sebelum keluar dari akun, atau saat izin notifikasi dicabut. */
    public function destroy(Request $request, string $installation): JsonResponse
    {
        $this->customer($request)->appDevices()->where('installation_id', $installation)->delete();

        return $this->success('Device removed.');
    }

    private function customer(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->roles()->exists(), 403);

        return $user;
    }
}
