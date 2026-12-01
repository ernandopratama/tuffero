<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Kelengkapan akun pelanggan: email terverifikasi, WhatsApp terverifikasi, dan minimal satu alamat tersimpan.
 * Dipakai setelah masuk: akun lengkap ke beranda, akun belum lengkap ke /akun dengan popup yang menyebut kekurangannya.
 */
class AccountCompletion
{
    public const PROMPT_KEY = 'store.complete_prompt';

    /** @return array{email: bool, phone: bool, address: bool, complete: bool} */
    public function status(User $user): array
    {
        $status = [
            'email' => $user->email_verified_at !== null,
            'phone' => $user->phone !== null && $user->phone_verified_at !== null,
            'address' => $user->addresses()->exists(),
        ];

        return $status + ['complete' => ! in_array(false, $status, true)];
    }

    /** Syarat checkout member: email dan nomor WhatsApp terverifikasi. Alamat diisi di checkout, jadi tidak disyaratkan di sini. */
    public static function checkoutReady(User $user): bool
    {
        return $user->email_verified_at !== null && $user->phone !== null && $user->phone_verified_at !== null;
    }

    /**
     * Tujuan setelah masuk. Akun belum lengkap menandai sesi supaya /akun menampilkan popup satu kali.
     * Staf tidak dinilai: tujuan mereka ditentukan area admin.
     */
    public function destinationAfterLogin(User $user, Request $request): string
    {
        if ($user->roles()->exists()) {
            return '/';
        }

        if ($this->status($user)['complete']) {
            return '/';
        }

        $request->session()->put(self::PROMPT_KEY, true);

        return '/akun';
    }
}
