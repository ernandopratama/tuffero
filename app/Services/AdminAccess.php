<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * D-185: batas akses dashboard staf per IP dan jam kerja (WIB). Super Admin tidak pernah dibatasi, jadi tidak ada yang terkunci.
 * Pelanggan (akun tanpa role) tidak terpengaruh. Daftar IP kosong berarti batas IP tidak berlaku.
 */
class AdminAccess
{
    public const MESSAGE = 'Akses dashboard untuk akun ini dibatasi dari jaringan atau jam ini. Hubungi Super Admin.';

    /** Alasan ditolak (`ip` atau `hours`), atau null bila boleh. */
    public static function denial(User $user, Request $request): ?string
    {
        $roles = $user->getRoleNames();

        if ($roles->isEmpty() || $roles->contains(PermissionCatalog::SUPER_ADMIN)) {
            return null;
        }

        $s = Setting::where('key', 'like', 'admin_access.%')->pluck('value', 'key');

        $ips = self::ipList((string) ($s['admin_access.ips'] ?? ''));
        if (($s['admin_access.ip_enabled'] ?? '0') === '1' && $ips !== [] && ! IpUtils::checkIp((string) $request->ip(), $ips)) {
            return 'ip';
        }

        if (($s['admin_access.hours_enabled'] ?? '0') === '1') {
            $now = now(VisitorTracker::TZ);
            $days = explode(',', (string) ($s['admin_access.days'] ?? ''));
            $time = $now->format('H:i');
            $start = (string) ($s['admin_access.hours_start'] ?? '00:00');
            $end = (string) ($s['admin_access.hours_end'] ?? '23:59');
            // Jam yang melewati tengah malam (mis. 22:00 sampai 06:00) juga didukung.
            $inHours = $start <= $end ? $time >= $start && $time < $end : $time >= $start || $time < $end;

            if (! in_array((string) $now->dayOfWeekIso, $days, true) || ! $inHours) {
                return 'hours';
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function ipList(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $value) ?: [])));
    }

    /** Entri yang bukan IP atau CIDR yang sah. @return list<string> */
    public static function invalidEntries(string $value): array
    {
        return array_values(array_filter(self::ipList($value), function (string $entry) {
            [$ip, $mask] = array_pad(explode('/', $entry, 2), 2, null);
            $valid = filter_var($ip, FILTER_VALIDATE_IP) !== false;
            if ($valid && $mask !== null) {
                $max = str_contains($ip, ':') ? 128 : 32;
                $valid = ctype_digit($mask) && (int) $mask >= 8 && (int) $mask <= $max;
            }

            return ! $valid;
        }));
    }
}
