<?php

namespace App\Console\Commands;

use App\Services\SystemHealthService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('security:check')]
#[Description('Cek pengerasan production (debug, HTTPS, cookie, HSTS, proxy, kunci sandbox, log) dari config yang dimuat. Nilai rahasia tidak dicetak.')]
class SecurityCheck extends Command
{
    public function handle(SystemHealthService $health): int
    {
        if (! app()->isProduction()) {
            $this->warn('APP_ENV='.app()->environment().': hasil dinilai dengan aturan production, wajar bila merah di lokal atau dev.');
        }

        $checks = $health->securityChecks();
        $this->table(['Cek', 'Status', 'Detail'], array_map(fn (array $c) => [$c['label'], strtoupper($c['status']), $c['detail']], $checks));
        $this->line('Belum dicek di sini: redirect HTTP ke HTTPS dan header HSTS dari luar (curl -I), mode SSL Cloudflare, izin berkas, akses /.env dan /.git (lihat DEPLOYMENT_RUNBOOK.md).');

        return collect($checks)->contains('status', 'bad') ? self::FAILURE : self::SUCCESS;
    }
}
