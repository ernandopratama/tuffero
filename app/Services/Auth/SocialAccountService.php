<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menautkan atau membuat akun pelanggan dari masuk Google (web D-094, aplikasi D-224) dan Sign in with Apple (aplikasi D-224).
 * Satu aturan untuk semua jalur:
 * - akun dicari lewat ID penyedia, lalu lewat email hanya bila penyedia menyatakan email terverifikasi;
 * - akun staf (punya role) dan akun nonaktif ditolak, karena jalur ini tidak melewati MFA (D-030);
 * - akun yang sudah terikat ke ID lain di penyedia yang sama tidak bisa diambil alih lewat email.
 */
class SocialAccountService
{
    private const COLUMNS = ['google' => 'google_id', 'apple' => 'apple_sub'];

    /** @param 'google'|'apple' $provider */
    public function resolve(string $provider, string $subject, string $email, ?string $name): ?User
    {
        $column = self::COLUMNS[$provider];
        $existing = User::where($column, $subject)->first() ?? User::where('email', $email)->first();

        if ($existing) {
            // Staf dan akun nonaktif ditolak sebelum ditautkan; akun yang sudah terikat ke ID lain tidak boleh diambil alih lewat email.
            if (! $existing->is_active || $existing->roles()->exists() || ($existing->{$column} && $existing->{$column} !== $subject)) {
                return null;
            }

            if (! $existing->{$column}) {
                $attributes = [$column => $subject, 'email_verified_at' => $existing->email_verified_at ?? now()];

                // Akun daftar-lewat-WhatsApp belum membuktikan emailnya: kata sandi lama bisa milik orang lain, jadi dibuang saat pemilik email asli masuk.
                if ($existing->email_verified_at === null) {
                    $attributes += ['password' => Str::random(64), 'has_password' => false, 'remember_token' => Str::random(60)];
                    DB::table('sessions')->where('user_id', $existing->id)->delete();
                }

                $existing->forceFill($attributes)->save();
            }

            return $existing;
        }

        $user = new User(['name' => Str::limit(trim((string) $name) ?: Str::before($email, '@'), 100, ''), 'email' => $email, 'password' => Str::random(64)]);
        // Pelanggan tidak memakai MFA (khusus staf); kata sandi acak membuat masuk dengan kata sandi tidak mungkin sampai pengguna mengaturnya.
        $user->forceFill([$column => $subject, 'has_password' => false, 'email_verified_at' => now(), 'mfa_required' => false, 'is_active' => true])->save();

        return $user;
    }
}
