<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Pemeriksaan jalannya sistem untuk Super Admin: database, cache, penyimpanan, disk, konfigurasi, penjadwal, dan antrean.
 * Semua pemeriksaan lokal dan murah; tidak ada panggilan ke layanan luar, dan isi log, kunci, atau data pelanggan tidak ikut keluar.
 *
 * Penjadwal dan antrean dibuktikan lewat detak: tugas terjadwal yang menulis waktu ke cache tiap menit, dan job QueueHeartbeat
 * tiap 5 menit yang hanya dijalankan worker hidup. Tanpa detak, "tidak ada job menunggu" tidak membuktikan worker hidup.
 */
class SystemHealthService
{
    public const SCHEDULER_KEY = 'system:scheduler_heartbeat';

    public const QUEUE_KEY = 'system:queue_heartbeat';

    /** Detak lebih tua dari ini dianggap mati: penjadwal 1 menit sekali, antrean 5 menit sekali. */
    public const SCHEDULER_STALE = 5 * 60;

    private const QUEUE_STALE = 15 * 60;

    private const OLDEST_JOB_STALE = 10 * 60;

    private bool $absoluteTimes = false;

    /**
     * @param  bool  $absoluteTimes  true untuk isi yang disimpan atau dikirim (lonceng, email): jam tetap, bukan "5 jam yang lalu"
     * @return list<array{key: string, label: string, status: string, detail: string}>
     */
    public function checks(bool $absoluteTimes = false): array
    {
        $this->absoluteTimes = $absoluteTimes;

        return [
            $this->database(),
            $this->cache(),
            $this->storage(),
            $this->disk(),
            ...$this->serverLoad(),
            // Dari konsol (`system:alert`) tidak ada permintaan HTTP, jadi skema permintaan tidak dinilai (null).
            ...(app()->isProduction() ? $this->securityChecks(app()->runningInConsole() ? null : request()->isSecure()) : [$this->config()]),
            $this->scheduler(),
            $this->queue(),
            $this->backup(),
            $this->logErrors(),
        ];
    }

    /**
     * Backup terakhir dari berkas status `backup:run` (SEC-14). Ambang di config/backup.php: database 7 jam (jadwal 6 jam),
     * berkas 26 jam (jadwal harian). Hanya waktu, ukuran, dan status off-site yang tampil.
     *
     * @return array{key: string, label: string, status: string, detail: string}
     */
    private function backup(): array
    {
        $status = app(BackupService::class)->status();
        $success = isset($status['last_success_at']) ? CarbonImmutable::parse($status['last_success_at']) : null;

        if (! $success && empty($status['last_failure_at'])) {
            return $this->missing('backup', 'Backup', 'Belum ada backup. Siapkan kunci publik GPG dan rclone, lalu cron `schedule:run` menjalankan `backup:run` (lihat runbook bagian Backup dan Restore).');
        }

        $failure = isset($status['last_failure_at']) ? CarbonImmutable::parse($status['last_failure_at']) : null;
        if ($failure && (! $success || $failure->gt($success))) {
            return $this->check('backup', 'Backup', 'bad', 'Backup terakhir gagal '.$this->ago($failure->getTimestamp()).': '.rtrim($status['last_error'] ?? 'tanpa keterangan', '.').'. Lihat storage/logs.');
        }

        $issues = [];
        $database = CarbonImmutable::parse($status['last_database_at'] ?? $status['last_success_at']);
        if ($database->lt(now()->subHours((int) config('backup.database_stale_hours')))) {
            $issues[] = 'database terakhir '.$this->ago($database->getTimestamp());
        }
        $files = isset($status['last_files_at']) ? CarbonImmutable::parse($status['last_files_at']) : null;
        if (! $files || $files->lt(now()->subHours((int) config('backup.files_stale_hours')))) {
            $issues[] = $files ? 'berkas terakhir '.$this->ago($files->getTimestamp()) : 'berkas belum pernah dibackup';
        }
        if ($issues) {
            return $this->check('backup', 'Backup', 'bad', 'Backup terlambat: '.implode(', ', $issues).'.');
        }

        $detail = sprintf('Terakhir %s, %.1f MB terenkripsi.', $this->ago($success->getTimestamp()), ($status['last_size_bytes'] ?? 0) / 1048576);

        return ($status['offsite'] ?? false)
            ? $this->check('backup', 'Backup', 'ok', $detail.' Tersalin off-site.')
            : $this->check('backup', 'Backup', 'warn', $detail.' Hanya di server ini: BACKUP_RCLONE_REMOTE belum diisi.');
    }

    /** PROPOSED: peringatan mulai 1 galat dalam 24 jam, masalah mulai 10. Batas ini belum diputuskan tim. */
    public const LOG_ERRORS_BAD = 10;

    public const LOG_ACK_KEY = 'system:log_errors_ack';

    /** Hanya ekor berkas log ini yang dibaca, supaya log besar tidak memperlambat halaman. */
    private const LOG_TAIL_BYTES = 512 * 1024;

    /**
     * Jumlah galat (ERROR sampai EMERGENCY) 24 jam terakhir di berkas log aplikasi. Hanya menghitung baris pembuka entri log;
     * isi pesan tidak dibaca keluar karena bisa memuat data pelanggan. WARNING dan di bawahnya tidak dihitung, begitu pula entri
     * dari environment lain (misalnya `testing`) yang menulis ke berkas yang sama.
     *
     * @return array{key: string, label: string, status: string, detail: string}
     */
    private function logErrors(): array
    {
        $path = (string) config('logging.channels.single.path', storage_path('logs/laravel.log'));
        $pattern = dirname($path).'/'.pathinfo($path, PATHINFO_FILENAME).'*.log';
        $since = CarbonImmutable::now()->subDay();
        // Galat yang sudah ditandai ditangani tidak dihitung lagi; hanya yang terjadi sesudahnya.
        $ack = (int) Cache::get(self::LOG_ACK_KEY, 0);
        if ($ack > $since->getTimestamp()) {
            $since = CarbonImmutable::createFromTimestamp($ack);
        }
        // Nama saluran log = APP_ENV. Hanya entri environment ini yang dihitung, jadi galat sengaja dari `php artisan test`
        // (saluran `testing`, berkas log yang sama di lokal) tidak mengotori angka ini.
        $entry = '/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})[^\]]*\]\s+'.preg_quote((string) config('app.env'), '/').'\.(?:ERROR|CRITICAL|ALERT|EMERGENCY):/';
        $count = 0;
        $last = null;
        $truncated = false;

        foreach (glob($pattern) ?: [] as $file) {
            if (filemtime($file) < $since->getTimestamp()) {
                continue;
            }

            $handle = @fopen($file, 'rb');
            if (! $handle) {
                continue;
            }

            $size = filesize($file);
            if ($size > self::LOG_TAIL_BYTES) {
                fseek($handle, -self::LOG_TAIL_BYTES, SEEK_END);
                $truncated = true;
            }

            while (($line = fgets($handle)) !== false) {
                if (! preg_match($entry, $line, $match)) {
                    continue;
                }

                $at = CarbonImmutable::parse($match[1], config('app.timezone'));
                if ($at->gte($since)) {
                    $count++;
                    $last = $last === null || $at->gt($last) ? $at : $last;
                }
            }

            fclose($handle);
        }

        $handled = $ack > 0 && $ack >= CarbonImmutable::now()->subDay()->getTimestamp() ? ' Dihitung sejak ditandai ditangani '.$this->ago($ack).'.' : '';

        if ($count === 0) {
            return $this->check('log_errors', 'Galat aplikasi (24 jam)', 'ok', 'Tidak ada galat di log.'.$handled);
        }

        return $this->check(
            'log_errors',
            'Galat aplikasi (24 jam)',
            $count >= self::LOG_ERRORS_BAD ? 'bad' : 'warn',
            "$count galat di log, terakhir ".$this->ago($last->getTimestamp()).($truncated ? ' (dihitung dari 512 KB terakhir)' : '').'. Buka storage/logs di server untuk isinya.'.$handled,
        );
    }

    /**
     * Tandai galat log yang ada sekarang sebagai sudah ditangani: hanya galat sesudah saat ini yang dihitung. Berkas log tidak diubah
     * atau dihapus, jadi riwayatnya tetap ada di server. Disimpan di cache, tanpa tabel baru.
     */
    public function acknowledgeLogErrors(): void
    {
        Cache::forever(self::LOG_ACK_KEY, time());
        Cache::forget(DashboardService::HEALTH_CACHE_KEY);
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function database(): array
    {
        try {
            DB::select('select 1');

            return $this->check('database', 'Database', 'ok', 'Terhubung');
        } catch (Throwable) {
            return $this->check('database', 'Database', 'bad', 'Tidak bisa terhubung ke database');
        }
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function cache(): array
    {
        try {
            Cache::put('system:health_ping', 'pong', 10);

            return Cache::get('system:health_ping') === 'pong'
                ? $this->check('cache', 'Cache', 'ok', 'Bisa ditulis dan dibaca')
                : $this->check('cache', 'Cache', 'bad', 'Nilai yang ditulis tidak terbaca kembali');
        } catch (Throwable) {
            return $this->check('cache', 'Cache', 'bad', 'Cache tidak bisa dipakai');
        }
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function storage(): array
    {
        $blocked = collect([storage_path('app'), storage_path('logs'), storage_path('framework/cache')])->reject(fn (string $path) => is_dir($path) && is_writable($path));

        return $blocked->isEmpty()
            ? $this->check('storage', 'Penyimpanan', 'ok', 'Folder storage bisa ditulis')
            : $this->check('storage', 'Penyimpanan', 'bad', 'Folder tidak bisa ditulis: '.$blocked->map(fn (string $path) => basename(dirname($path)).'/'.basename($path))->implode(', '));
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function disk(): array
    {
        $free = @disk_free_space(base_path());
        $total = @disk_total_space(base_path());

        if (! $free || ! $total) {
            return $this->check('disk', 'Ruang disk', 'warn', 'Sisa ruang tidak bisa dibaca');
        }

        $percent = (int) round($free / $total * 100);
        $detail = sprintf('Sisa %d%% (%.1f GB dari %.1f GB)', $percent, $free / 1024 ** 3, $total / 1024 ** 3);

        return $this->check('disk', 'Ruang disk', $percent < 5 ? 'bad' : ($percent < 15 ? 'warn' : 'ok'), $detail);
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function config(): array
    {
        $production = app()->isProduction();

        if ($production && config('app.debug')) {
            return $this->check('config', 'Konfigurasi', 'bad', 'APP_DEBUG menyala di produksi, galat bisa membocorkan data');
        }

        return $this->check('config', 'Konfigurasi', 'ok', 'APP_ENV='.app()->environment().', debug '.(config('app.debug') ? 'menyala' : 'mati'));
    }

    /**
     * Pengerasan production (SEC-03, SEC-13), dinilai dengan aturan production di environment mana pun. Halaman Pengaturan
     * memakainya hanya di production; `php artisan security:check` selalu. Hanya membaca config yang sudah dimuat: .env tidak
     * dibuka dan nilai kunci tidak pernah ikut di detail, hanya nama variabel.
     *
     * @param  bool|null  $secureRequest  isSecure() permintaan yang sedang dilayani; null dari konsol (tidak ada permintaan).
     * @return list<array{key: string, label: string, status: string, detail: string}>
     */
    public function securityChecks(?bool $secureRequest = null): array
    {
        return [
            $this->check('debug', 'APP_DEBUG', config('app.debug') ? 'bad' : 'ok', config('app.debug') ? 'APP_DEBUG menyala: galat bisa menampilkan stack trace dan konfigurasi' : 'Mati, halaman galat tanpa detail'),
            $this->https($secureRequest),
            $this->sessionCookie(),
            $this->hsts(),
            $this->trustedProxies(),
            $this->sandboxKeys(),
            $this->logLevel(),
        ];
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function https(?bool $secureRequest): array
    {
        $issues = [];
        if (! str_starts_with((string) config('app.url'), 'https://')) {
            $issues[] = 'APP_URL bukan https://';
        }
        if ($secureRequest === false) {
            $issues[] = 'permintaan ini sampai ke Laravel lewat HTTP (cek Cloudflare Full strict, Nginx, atau TRUSTED_PROXIES)';
        }

        return $issues
            ? $this->check('https', 'HTTPS', 'bad', ucfirst(implode('; ', $issues)))
            : $this->check('https', 'HTTPS', 'ok', $secureRequest ? 'APP_URL https dan permintaan ini lewat HTTPS' : 'APP_URL https (skema permintaan tidak dicek dari konsol)');
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function sessionCookie(): array
    {
        $bad = [];
        $warn = [];
        if (! config('session.secure')) {
            $bad[] = 'cookie sesi tanpa Secure (SESSION_SECURE_COOKIE)';
        }
        if (str_starts_with((string) config('session.cookie'), '__Host-') && (filled(config('session.domain')) || config('session.path') !== '/')) {
            $bad[] = 'cookie __Host- ditolak browser bila SESSION_DOMAIN diisi atau SESSION_PATH bukan "/"';
        }
        if (! config('session.http_only')) {
            $bad[] = 'cookie sesi tanpa HttpOnly';
        }
        if (! config('session.enforce_limits')) {
            $bad[] = 'batas login per role dimatikan (SESSION_ENFORCE_LIMITS=false, D-205)';
        }
        if (! in_array(strtolower((string) config('session.same_site')), ['lax', 'strict'], true)) {
            $warn[] = 'SameSite bukan lax atau strict';
        }
        if (! config('session.encrypt')) {
            $warn[] = 'isi sesi tidak dienkripsi (SESSION_ENCRYPT)';
        }

        $status = $bad ? 'bad' : ($warn ? 'warn' : 'ok');

        return $this->check('session_cookie', 'Cookie sesi', $status, $status === 'ok' ? 'Secure, HttpOnly, SameSite='.config('session.same_site').', isi terenkripsi' : ucfirst(implode('; ', [...$bad, ...$warn])));
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function hsts(): array
    {
        $maxAge = (int) config('security.hsts_max_age');

        return match (true) {
            $maxAge <= 0 => $this->check('hsts', 'HSTS', 'bad', 'Mati (HSTS_MAX_AGE=0). Nyalakan bertahap sesuai runbook setelah HTTPS terbukti'),
            $maxAge < 31536000 => $this->check('hsts', 'HSTS', 'warn', "max-age={$maxAge} detik, tahap bertahap; naikkan sampai 31536000 sesuai runbook"),
            default => $this->check('hsts', 'HSTS', 'ok', "max-age={$maxAge} detik, dikirim hanya lewat HTTPS"),
        };
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function trustedProxies(): array
    {
        $proxies = (array) config('app.trusted_proxies');

        return match (true) {
            $proxies === [] => $this->check('trusted_proxies', 'Proxy tepercaya', 'warn', 'TRUSTED_PROXIES kosong: di belakang Cloudflare semua pengunjung terlihat ber-IP Cloudflare (rate limit dan D-122)'),
            in_array('*', $proxies, true) => $this->check('trusted_proxies', 'Proxy tepercaya', 'warn', 'TRUSTED_PROXIES=* mempercayai semua pengirim: aman hanya bila firewall menolak semua selain Cloudflare'),
            default => $this->check('trusted_proxies', 'Proxy tepercaya', 'ok', count($proxies).' rentang dipercaya'),
        };
    }

    /**
     * Kunci sandbox atau mode uji di server production. Hanya nama variabel yang dilaporkan, bukan nilainya.
     * Awalan `SB-` (Midtrans) dan `biteship_test` (Biteship) adalah format kunci uji yang dikenal; belum diverifikasi dengan kunci asli.
     *
     * @return array{key: string, label: string, status: string, detail: string}
     */
    private function sandboxKeys(): array
    {
        $found = [];
        if (filled(config('services.midtrans.server_key')) && (! config('services.midtrans.is_production') || str_starts_with((string) config('services.midtrans.server_key'), 'SB-'))) {
            $found[] = 'Midtrans (MIDTRANS_IS_PRODUCTION atau MIDTRANS_SERVER_KEY)';
        }
        if (filled(config('services.doku.client_id')) && ! config('services.doku.is_production')) {
            $found[] = 'DOKU (DOKU_IS_PRODUCTION)';
        }
        if (str_starts_with((string) config('services.biteship.key'), 'biteship_test')) {
            $found[] = 'Biteship (BITESHIP_API_KEY)';
        }

        return $found
            ? $this->check('sandbox_keys', 'Kunci sandbox', 'bad', 'Mode atau kunci sandbox terdeteksi: '.implode(', ', $found))
            : $this->check('sandbox_keys', 'Kunci sandbox', 'ok', 'Tidak ada kunci sandbox yang dikenali');
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function logLevel(): array
    {
        $level = (string) config('logging.channels.daily.level');

        return $level === 'debug'
            ? $this->check('log_level', 'Level log', 'warn', 'LOG_LEVEL=debug: log cepat membesar dan bisa memuat data yang tidak perlu; production memakai warning')
            : $this->check('log_level', 'Level log', 'ok', "LOG_LEVEL={$level}");
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function scheduler(): array
    {
        $beat = (int) Cache::get(self::SCHEDULER_KEY, 0);

        if ($beat === 0) {
            return $this->missing('scheduler', 'Penjadwal', 'Belum ada detak. Pastikan cron `php artisan schedule:run` tiap menit berjalan (lokal: `composer dev` atau `php artisan schedule:work`). Tanpa ini pesanan tidak kedaluwarsa dan stok tertahan.');
        }

        $age = time() - $beat;

        return $age > self::SCHEDULER_STALE
            ? $this->check('scheduler', 'Penjadwal', 'bad', 'Detak terakhir '.$this->ago($beat).'. Penjadwal berhenti: pesanan tidak kedaluwarsa dan stok tertahan.')
            : $this->check('scheduler', 'Penjadwal', 'ok', 'Berjalan, detak terakhir '.$this->ago($beat));
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function queue(): array
    {
        $beat = (int) Cache::get(self::QUEUE_KEY, 0);
        $stats = $this->queueStats();
        $issues = [];
        $status = 'ok';

        if ($beat === 0) {
            return $this->missing('queue', 'Antrean', 'Belum ada detak. Pastikan `php artisan queue:work` berjalan di bawah Supervisor, dan penjadwal aktif karena detak antrean dikirim oleh penjadwal.'.$this->queueSuffix($stats));
        }

        if (time() - $beat > self::QUEUE_STALE) {
            $status = 'bad';
            $issues[] = 'Detak terakhir '.$this->ago($beat).'. Worker antrean berhenti.';
        }

        if ($stats && $stats['oldest'] !== null && time() - $stats['oldest'] > self::OLDEST_JOB_STALE) {
            $status = 'bad';
            $issues[] = 'Job tertua menunggu sejak '.$this->ago($stats['oldest']).'.';
        }

        if ($stats && $stats['failed'] > 0) {
            $status = $status === 'bad' ? 'bad' : 'warn';
            $issues[] = $stats['failed'].' job gagal (tabel failed_jobs).';
        }

        $detail = $issues ? implode(' ', $issues) : 'Worker berjalan, detak terakhir '.$this->ago($beat).'.';

        return $this->check('queue', 'Antrean', $status, $detail.$this->queueSuffix($stats));
    }

    /** @return array{pending: int, oldest: ?int, failed: int}|null null bila antrean bukan driver database. */
    private function queueStats(): ?array
    {
        if (config('queue.default') !== 'database' || ! Schema::hasTable('jobs') || ! Schema::hasTable('failed_jobs')) {
            return null;
        }

        $ready = DB::table('jobs')->where('available_at', '<=', time());

        return [
            'pending' => (clone $ready)->count(),
            'oldest' => ($oldest = (clone $ready)->min('available_at')) ? (int) $oldest : null,
            'failed' => DB::table('failed_jobs')->count(),
        ];
    }

    /** @param array{pending: int, oldest: ?int, failed: int}|null $stats */
    private function queueSuffix(?array $stats): string
    {
        return $stats ? " Menunggu: {$stats['pending']}, gagal: {$stats['failed']}." : '';
    }

    /** Tanpa detak sama sekali: lokal hanya peringatan (worker sering memang tidak jalan), selain itu masalah. */
    private function missing(string $key, string $label, string $detail): array
    {
        return $this->check($key, $label, app()->environment('local') ? 'warn' : 'bad', $detail);
    }

    /**
     * CPU dan memori rata-rata 10 menit dari `server_metrics` (D-213). Kosong bila belum ada data; database mati sudah
     * dilaporkan pemeriksaan Database.
     *
     * @return list<array{key: string, label: string, status: string, detail: string}>
     */
    private function serverLoad(): array
    {
        try {
            return app(ServerMetrics::class)->checks();
        } catch (Throwable) {
            return [];
        }
    }

    private function ago(int $timestamp): string
    {
        $time = CarbonImmutable::createFromTimestamp($timestamp)->locale('id');

        return $this->absoluteTimes ? $time->timezone('Asia/Jakarta')->translatedFormat('j M Y H.i').' WIB' : $time->diffForHumans();
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function check(string $key, string $label, string $status, string $detail): array
    {
        return compact('key', 'label', 'status', 'detail');
    }
}
