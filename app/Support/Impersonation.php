<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * D-285: Super Admin masuk sebagai staf lain. Sesi web ditukar ke akun staf, jadi dashboard, menu, dan izin mengikuti staf itu;
 * ID Super Admin disimpan di sesi dan ditulis ke setiap entri audit selama itu.
 */
final class Impersonation
{
    public const KEY = 'impersonator_id';

    private const STAMP = 'impersonator_stamp';

    public static function id(?Request $request = null): ?int
    {
        $request ??= request();

        return $request->hasSession() ? $request->session()->get(self::KEY) : null;
    }

    public static function start(Request $request, User $admin, User $staff): void
    {
        AuditLog::record('auth.impersonate_start', $staff, [], $admin->id);
        self::switchTo($request, $staff);
        $request->session()->put([self::KEY => $admin->id, self::STAMP => self::stamp($admin)]);
    }

    /** Super Admin sudah nonaktif, turun role, ganti password, atau dikeluarkan dari semua perangkat sejak masuk sebagai staf. */
    public static function revoked(Request $request): bool
    {
        if (! $id = self::id($request)) {
            return false;
        }

        $admin = User::find($id);

        return ! $admin?->is_active || ! $admin->hasRole(PermissionCatalog::SUPER_ADMIN)
            || ! hash_equals(self::stamp($admin), (string) $request->session()->get(self::STAMP));
    }

    public static function stop(Request $request, User $admin): void
    {
        AuditLog::record('auth.impersonate_stop', $request->user(), [], $admin->id);
        $request->session()->forget([self::KEY, self::STAMP]);
        self::switchTo($request, $admin);
    }

    /**
     * Nama pelaku dengan tanda "oleh Super Admin" bila salah satu aksi itu dilakukan akun ini saat dipakai Super Admin.
     *
     * @param  list<string>  $actions
     */
    public static function actorName(?User $actor, Model $subject, array $actions): ?string
    {
        if (! $actor) {
            return null;
        }

        // Entri hasil masuk-sebagai sedikit, jadi dibaca sekali per jenis data, bukan per baris.
        $type = $subject::class;
        $logs = once(fn () => AuditLog::whereNotNull('impersonator_user_id')->where('auditable_type', $type)->get(['auditable_id', 'actor_user_id', 'action']));

        $via = $logs->contains(fn (AuditLog $log) => $log->auditable_id == $subject->getKey() && $log->actor_user_id === $actor->id && in_array($log->action, $actions, true));

        return $via ? $actor->name.' (oleh Super Admin)' : $actor->name;
    }

    /** Sesi yang ditukar tercatat atas nama staf, jadi tidak ikut terhapus bersama sesi Super Admin; pencabutan dikenali dari sini. */
    private static function stamp(User $admin): string
    {
        return hash_hmac('sha256', $admin->password.'|'.$admin->remember_token, (string) config('app.key'));
    }

    /** Batas sesi milik Super Admin dipertahankan; tanpa membuang hash kata sandi lama, Sanctum mengeluarkan sesi yang ditukar. */
    private static function switchTo(Request $request, User $user): void
    {
        $session = $request->session();
        $limits = $session->get(SessionLimits::KEY);
        $session->forget(['password_hash_web', 'password_hash_sanctum']);
        Auth::guard('web')->login($user);
        if ($limits !== null) {
            $session->put(SessionLimits::KEY, $limits);
        }
    }
}
