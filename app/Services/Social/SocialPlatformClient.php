<?php

namespace App\Services\Social;

use Carbon\CarbonImmutable;

/**
 * Satu platform media sosial lewat API resminya (OQ-31, D-216). Implementasi hanya membaca data akun Tuffero sendiri;
 * tidak ada aksi posting, komentar, atau pesan.
 */
interface SocialPlatformClient
{
    /** Kredensial app (ID dan secret) sudah diisi di `.env`. */
    public function configured(): bool;

    public function authorizeUrl(string $state, string $redirectUri): string;

    /**
     * Tukar kode OAuth dengan token.
     *
     * @return array{account_id: string, username: ?string, access_token: string, refresh_token: ?string, expires_in: ?int, refresh_expires_in: ?int, scopes: ?string}
     */
    public function exchangeCode(string $code, string $redirectUri): array;

    /**
     * Perbarui token sebelum kedaluwarsa.
     *
     * @return array{access_token: string, refresh_token: ?string, expires_in: ?int, refresh_expires_in: ?int}
     */
    public function refresh(string $accessToken, ?string $refreshToken): array;

    /** Perbarui token bila sisa masa berlakunya kurang dari ini (jam). */
    public function refreshBeforeHours(): int;

    /**
     * Angka akun untuk satu hari (zona Asia/Jakarta), dengan nama kolom `social_account_metrics`. Kolom yang tidak
     * disediakan API tidak dikirim (tersimpan `null`, artinya tidak tersedia).
     *
     * @return array<string, int>
     */
    public function accountMetrics(string $accessToken, string $accountId, CarbonImmutable $day): array;
}
