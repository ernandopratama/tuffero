<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Batas login staf per role (D-205): keluar otomatis setelah X menit tanpa aktivitas, dan paling lama Y menit sejak login.
 * Nilai disimpan di tabel role (null = bawaan) dan dibekukan ke sesi saat login, jadi perubahan baru berlaku di login berikutnya.
 * Pelanggan tidak memakai batas role: hanya batas tidak aktif lama (`session.customer_idle_minutes`), tanpa batas maksimal.
 */
final class SessionLimits
{
    /** D-223 (15 Des 2026): bawaan staf 1 minggu tidak aktif dan 1 minggu sejak login, jadi staf cukup login seminggu sekali. */
    public const IDLE_DEFAULT = 10080;

    public const MAX_DEFAULT = 10080;

    /** Ditetapkan pemilik 15 Des 2026 (D-223, sebelumnya 5 hari): Super Admin paling lama 1 minggu sejak login, tidak bisa diubah dari dashboard. */
    public const SUPER_ADMIN_MAX = 10080;

    /** @var list<int> 15 menit sampai 1 minggu */
    public const IDLE_OPTIONS = [15, 30, 60, 120, 240, 480, 720, 1440, 4320, 10080];

    /** @var list<int> 1 jam sampai 1 bulan (30 hari) */
    public const MAX_OPTIONS = [60, 240, 480, 720, 1440, 4320, 7200, 10080, 43200];

    /** Kunci sesi: batas yang dibekukan saat login dan waktu aktivitas terakhir (detik Unix). */
    public const KEY = 'session_limits';

    public const SEEN = 'session_seen_at';

    /**
     * Permintaan otomatis dari dashboard (polling lonceng, antrean tinjau, status sesi) bukan aktivitas pengguna,
     * jadi tidak memperpanjang batas tidak aktif.
     */
    private const BACKGROUND = [
        'api/v1/admin/notifications',
        'api/v1/admin/store-hours',
        'api/v1/admin/support-chats/unanswered',
        'api/v1/admin/orders/review-queue',
        'api/v1/auth/session',
    ];

    /**
     * @param  Model  $role  role Spatie (relasi `roles` di User bertipe Model)
     * @return array{idle: int, max: int}
     */
    public static function forRole(Model $role): array
    {
        $idle = (int) (data_get($role, 'session_idle_minutes') ?: self::IDLE_DEFAULT);
        $max = data_get($role, 'name') === PermissionCatalog::SUPER_ADMIN
            ? self::SUPER_ADMIN_MAX
            : (int) (data_get($role, 'session_max_minutes') ?: self::MAX_DEFAULT);

        return ['idle' => $idle, 'max' => $max];
    }

    /**
     * Batas untuk akun ini. Akun dengan lebih dari satu role memakai yang paling ketat. Null untuk pelanggan (tanpa role).
     *
     * @return array{idle: int, max: int}|null
     */
    public static function forUser(User $user): ?array
    {
        $limits = $user->roles->map(fn (Model $role) => self::forRole($role));

        return $limits->isEmpty() ? null : ['idle' => (int) $limits->min('idle'), 'max' => (int) $limits->min('max')];
    }

    public static function isBackground(Request $request): bool
    {
        return $request->isMethod('GET') && in_array($request->path(), self::BACKGROUND, true);
    }
}
