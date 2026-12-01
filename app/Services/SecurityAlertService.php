<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityChangeMail;
use App\Notifications\StaffEvent;
use Illuminate\Support\Facades\Notification;

/**
 * Peringatan perubahan sensitif untuk Super Admin (D-176): lonceng dan email. Dipicu dari satu tempat, yaitu saat entri
 * audit dibuat, jadi jalur baru ke aksi yang sama ikut terpantau. Pelaku juga menerima: bila akun Super Admin-nya
 * diambil alih, pemilik akun tetap tahu lewat email. Isi tidak memuat nilai lama atau baru (bisa data pribadi).
 */
class SecurityAlertService
{
    /** @var array<string, string> */
    public const ACTIONS = [
        'user.created' => 'Akun dibuat',
        'user.updated' => 'Akun diubah',
        'user.deleted' => 'Akun dihapus',
        'mfa.reset' => 'MFA direset',
        'user.sessions_revoked' => 'Sesi staf diakhiri',
        'role.created' => 'Role dibuat',
        'role.updated' => 'Role diubah',
        'role.deleted' => 'Role dihapus',
        'permission.created' => 'Izin dibuat',
        'permission.updated' => 'Izin diubah',
        'permission.deleted' => 'Izin dihapus',
        'setting.updated' => 'Pengaturan diubah',
    ];

    public function handle(AuditLog $log): void
    {
        $title = self::ACTIONS[$log->action] ?? null;

        if ($title === null || $this->concernsCustomerOnly($log)) {
            return;
        }

        // Gagal memberi tahu tidak boleh menggagalkan perubahan yang sedang disimpan.
        rescue(function () use ($log, $title) {
            $recipients = User::whereHas('roles', fn ($role) => $role->where('name', 'super-admin'))->where('is_active', true)->get();

            if ($recipients->isEmpty()) {
                return;
            }

            $actor = $log->actor_user_id ? (string) $log->actor?->name : '';
            $target = $this->target($log);
            $heading = $title.($target !== '' ? ': '.$target : '');
            $by = 'Oleh '.($actor !== '' ? $actor : 'sistem atau Terminal').($log->ip_address ? ', IP '.$log->ip_address : '');

            // Role dan izin sudah punya lonceng sendiri dari RoleService; di sini cukup emailnya, supaya tidak dobel.
            if (! str_starts_with($log->action, 'role.') && ! str_starts_with($log->action, 'permission.')) {
                Notification::sendNow($recipients, new StaffEvent('security_change', 'audit', $actor, $heading, $by));
            }
            // Email lewat antrean, dan baru dikirim setelah transaksi perubahan benar-benar tersimpan.
            Notification::send($recipients, (new SecurityChangeMail($heading, $by, $log->created_at->timezone('Asia/Jakarta')->format('d-m-Y H:i').' WIB'))->afterCommit());
        });
    }

    /** Menonaktifkan akun pelanggan juga tercatat sebagai `user.updated`, tetapi itu pekerjaan harian, bukan perubahan akses staf. */
    private function concernsCustomerOnly(AuditLog $log): bool
    {
        if ($log->action !== 'user.updated' || isset($log->changes['role'])) {
            return false;
        }

        $user = $log->auditable;

        return $user instanceof User && $user->getRoleNames()->isEmpty();
    }

    private function target(AuditLog $log): string
    {
        $name = $log->changes['key'] ?? $log->changes['name'] ?? null;

        if (is_string($name)) {
            return $name;
        }

        $model = $log->auditable;

        return (string) ($model?->getAttribute('name') ?? $model?->getAttribute('key') ?? '');
    }
}
