<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pemeriksaan Cloudflare Turnstile di server. Di luar local dan testing, rahasia kosong atau gangguan jaringan berarti ditolak.
 */
class TurnstileService
{
    public function passes(?string $token, string $ip): bool
    {
        $secret = config('services.turnstile.secret');

        if (blank($secret)) {
            return app()->environment('local', 'testing');
        }

        if (blank($token)) {
            return $this->reject('token kosong: widget di browser tidak menerbitkan token');
        }

        try {
            $response = Http::asForm()->timeout(5)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => $secret,
                'response' => $token,
                'remoteip' => $ip,
            ]);
        } catch (\Throwable $e) {
            // Pesan galat koneksi hanya memuat alamat tujuan; rahasia dan token ada di badan permintaan.
            return $this->reject('siteverify tidak terjangkau: '.$e->getMessage());
        }

        if ($response->json('success') === true) {
            return true;
        }

        return $this->reject('ditolak Cloudflare: '.implode(', ', (array) $response->json('error-codes', [])));
    }

    /** Hanya alasan yang dicatat: tanpa token, rahasia, atau IP pengunjung. */
    private function reject(string $reason): bool
    {
        Log::warning('Turnstile ditolak.', ['alasan' => $reason]);

        return false;
    }
}
