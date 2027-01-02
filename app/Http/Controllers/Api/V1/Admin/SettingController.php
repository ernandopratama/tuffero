<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSettingRequest;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\AdminAccess;
use App\Services\ConnectionChannels;
use App\Services\PaymentGateways;
use App\Services\RegistrationService;
use App\Services\ReturnBlockRuleService;
use App\Services\SiteLock;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class SettingController extends Controller
{
    use ApiResponse;

    /** Nilai yang memang tampil ke pengunjung (is_public); tanpa login. */
    public function publicSettings(): JsonResponse
    {
        $settings = Setting::where('is_public', true)->whereIn('key', array_keys(Setting::RULES))->pluck('value', 'key');

        return $this->success('Settings retrieved.', ['settings' => $settings]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = Setting::whereIn('key', array_keys(Setting::RULES));

        // Admin Toko hanya mengelola kontak (settings.manage_contact); Super Admin semua.
        if (! $request->user()->can('settings.manage')) {
            $query->whereIn('group', Setting::STORE_ADMIN_GROUPS);
        }

        $settings = $query->orderBy('id')->get(['key', 'value', 'type', 'group', 'is_public', 'updated_at']);

        // Lingkungan dan bawaan master koneksi, supaya dropdown "Ikuti lingkungan" menyebut nilai yang sebenarnya berlaku.
        return $this->success('Settings retrieved.', ['settings' => $settings, 'environment' => [
            'name' => app()->environment(),
            'connection_default' => ConnectionChannels::environmentDefault(),
        ], 'payment_gateways' => $request->user()->can('settings.manage') ? [
            'options' => PaymentGateways::overview(),
            'doku_webhook_path' => '/api/v1/webhooks/doku',
        ] : null, 'site_lock_password_set' => $request->user()->can('settings.manage') && SiteLock::passwordHash() !== '']);
    }

    /** D-162: hanya hash yang disimpan; nilai password tidak pernah masuk respons atau audit log. */
    public function siteLockPassword(Request $request): JsonResponse
    {
        $data = $request->validate(
            ['password' => ['required', 'string', 'min:8', 'max:72', 'confirmed']],
            ['password.required' => 'Password wajib diisi.', 'password.min' => 'Password minimal 8 karakter.', 'password.max' => 'Password maksimal 72 karakter.', 'password.confirmed' => 'Ulangan password tidak sama.'],
        );

        DB::transaction(function () use ($data, $request) {
            $setting = Setting::updateOrCreate(
                ['key' => SiteLock::PASSWORD_KEY],
                ['value' => Hash::make($data['password']), 'type' => 'string', 'group' => 'access', 'is_public' => false, 'updated_by_user_id' => $request->user()->id],
            );

            AuditLog::record('setting.updated', $setting, ['key' => SiteLock::PASSWORD_KEY], $request->user()->id);
        });

        return $this->success('Password situs disimpan.');
    }

    /** D-178: lima perubahan terakhir satu pengaturan, dari audit log. Route juga mewajibkan `audit.view`. */
    public function history(Request $request, Setting $setting): JsonResponse
    {
        abort_unless(array_key_exists($setting->key, Setting::RULES), 404);
        // Sama seperti saat mengubah: tanpa settings.manage hanya grup milik Admin Toko.
        abort_unless($request->user()->can('settings.manage') || in_array($setting->group, Setting::STORE_ADMIN_GROUPS, true), 403);

        $items = AuditLog::with('actor:id,name')
            ->where('action', 'setting.updated')->where('auditable_type', Setting::class)->where('auditable_id', $setting->getKey())
            ->latest('id')->limit(5)->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->public_id,
                'actor' => $log->actor?->name,
                'old' => $log->changes['old'] ?? null,
                'new' => $log->changes['new'] ?? null,
                'created_at' => $log->created_at,
            ]);

        return $this->success('Setting history retrieved.', ['items' => $items]);
    }

    public function update(UpdateSettingRequest $request, Setting $setting): JsonResponse
    {
        $old = $setting->value;
        $new = $request->validated('value');
        $new = $new === null ? null : (string) $new;

        // D-133: blokir otomatis retur hanya menyala lewat pengajuan yang disetujui Pemilik, bukan lewat Pengaturan.
        if ($setting->key === ReturnBlockRuleService::KEY && $new === '1' && $old !== '1') {
            throw ValidationException::withMessages(['value' => 'Blokir otomatis dinyalakan lewat halaman Pelanggan Diblokir dan butuh persetujuan Pemilik.']);
        }

        // D-146: daftar wajib WhatsApp hanya boleh menyala bila kode WhatsApp dan Turnstile sudah dikonfigurasi di server; kalau tidak, pendaftaran pasti gagal.
        if ($setting->key === RegistrationService::SETTING_KEY && $new === '1' && $old !== '1' && ! RegistrationService::whatsappReady()) {
            throw ValidationException::withMessages(['value' => 'Kunci WhatsApp (WHATSAPP_TOKEN, WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_OTP_TEMPLATE) dan Turnstile (TURNSTILE_SECRET_KEY) belum diisi di server, jadi pendaftaran akan gagal. Isi dulu di .env, lalu coba lagi.']);
        }

        // D-185: daftar IP dashboard hanya berisi IP atau CIDR yang sah; dipisah koma, spasi, atau baris baru.
        if ($setting->key === 'admin_access.ips' && $new !== null && ($bad = AdminAccess::invalidEntries($new)) !== []) {
            throw ValidationException::withMessages(['value' => 'Bukan IP atau CIDR yang sah: '.implode(', ', array_slice($bad, 0, 5)).'.']);
        }

        if ($setting->key === 'admin_access.ip_enabled' && $new === '1' && AdminAccess::ipList((string) Setting::where('key', 'admin_access.ips')->value('value')) === []) {
            throw ValidationException::withMessages(['value' => 'Isi dan simpan daftar IP dulu, baru nyalakan batas IP.']);
        }

        if (in_array($setting->key, [SiteLock::ENABLED_KEY, SiteLock::ORDERS_KEY], true) && $new === '1' && SiteLock::passwordHash() === '') {
            throw ValidationException::withMessages(['value' => 'Simpan password situs dulu, baru nyalakan kunci.']);
        }

        if ($setting->key === PaymentGateways::KEY && $new !== $old && ! PaymentGateways::service($new)->enabled()) {
            throw ValidationException::withMessages(['value' => 'Kunci '.PaymentGateways::NAMES[$new].' belum lengkap di .env server'.($new === 'doku' ? ', atau masih mode Sandbox di server production' : '').'. Isi dulu, jalankan php artisan config:clear, lalu coba lagi.']);
        }

        if ($old !== $new) {
            DB::transaction(function () use ($setting, $old, $new, $request) {
                $setting->update(['value' => $new, 'updated_by_user_id' => $request->user()->id]);

                AuditLog::record('setting.updated', $setting, ['key' => $setting->key, 'old' => $old, 'new' => $new], $request->user()->id);
            });
        }

        return $this->success('Setting updated.', ['key' => $setting->key, 'value' => $setting->value]);
    }
}
