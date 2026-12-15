<?php

namespace App\Services;

use App\Models\SiteVisit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Pemakaian server untuk halaman Sistem dan Server (D-213): CPU, memori, swap, disk, dan load dibaca langsung dari /proc
 * di server yang sama, tanpa SSH. Hanya dibaca oleh perintah `server:metrics` (CLI dari cron): PHP-FPM CloudPanel memakai
 * open_basedir sehingga /proc tidak terbaca dari permintaan web. Perintah itu menaruh sampel terbaru di cache tiap 5 detik
 * (tampilan langsung) dan menyimpan rata-rata per menit ke `server_metrics` (grafik, 30 hari).
 *
 * Di hosting tanpa /proc (staging Jagoan, Windows lokal) tidak ada yang dicatat dan halaman menampilkan "tidak tersedia".
 */
class ServerMetrics
{
    public const LIVE_KEY = 'server:live';

    public const STORAGE_KEY = 'server:storage';

    public const KEEP_DAYS = 30;

    /** Rentang grafik dalam menit. */
    public const RANGES = ['30m' => 30, '24h' => 1440, '7d' => 10080, '30d' => 43200];

    /** Sampel langsung lebih tua dari ini dianggap mati (perintah berhenti atau staging). */
    private const LIVE_STALE = 120;

    /** Titik grafik paling banyak per rentang; data per menit dirata-rata ke sejumlah ini. */
    private const POINTS = 120;

    /** Rata-rata 10 menit terakhir: Periksa mulai 80%, Bermasalah mulai 90% (usulan D-213). */
    private const WARN = 80;

    private const BAD = 90;

    public function __construct(private readonly string $proc = '/proc') {}

    public function available(): bool
    {
        return is_readable($this->proc.'/stat') && is_readable($this->proc.'/meminfo') && is_readable($this->proc.'/loadavg');
    }

    /**
     * Ambil `$samples` sampel berjarak `$interval` detik, taruh tiap sampel di cache, lalu simpan rata-ratanya sebagai satu baris.
     * Mengembalikan false bila /proc tidak terbaca.
     */
    public function collect(int $samples, int $interval): bool
    {
        if (! $this->available()) {
            return false;
        }

        $ticks = $this->cpuTicks();
        $rows = [];

        for ($i = 0; $i < max(1, $samples); $i++) {
            if ($interval > 0) {
                sleep($interval);
            }
            $now = $this->cpuTicks();
            $rows[] = $sample = $this->sample($ticks, $now);
            $ticks = $now;
            Cache::put(self::LIVE_KEY, $sample + $this->facts() + ['at' => now()->timestamp], self::LIVE_STALE);
        }

        $avg = fn (string $key) => ($values = array_filter(array_column($rows, $key), 'is_numeric')) ? round(array_sum($values) / count($values), 2) : null;

        DB::table('server_metrics')->insert([
            'recorded_at' => now(),
            ...collect(['cpu', 'memory', 'swap', 'disk', 'load1', 'load5', 'load15'])->mapWithKeys(fn ($key) => [$key => $avg($key)])->all(),
        ]);
        DB::table('server_metrics')->where('recorded_at', '<', now()->subDays(self::KEEP_DAYS))->delete();

        if (! Cache::has(self::STORAGE_KEY)) {
            Cache::put(self::STORAGE_KEY, ['app' => $this->folderSize(storage_path('app')), 'logs' => $this->folderSize(storage_path('logs'))], now()->addHour());
        }

        return true;
    }

    /** @return array<string, mixed>|null Sampel terbaru, atau null bila tidak ada pencatat yang hidup. */
    public function live(): ?array
    {
        $live = Cache::get(self::LIVE_KEY);

        return is_array($live) && ($live['at'] ?? 0) >= now()->timestamp - self::LIVE_STALE ? $live : null;
    }

    /** @return list<array<string, float|int|null>> Grafik untuk rentang, waktu dalam milidetik. */
    public function series(string $range): array
    {
        $minutes = self::RANGES[$range] ?? self::RANGES['30m'];
        $start = now()->subMinutes($minutes);
        $bucket = $minutes * 60 / self::POINTS;
        $columns = ['cpu', 'memory', 'disk', 'load1', 'load5', 'load15'];

        return DB::table('server_metrics')->where('recorded_at', '>=', $start)->orderBy('recorded_at')->get(['recorded_at', ...$columns])
            ->groupBy(fn ($row) => $minutes <= self::POINTS ? $row->recorded_at : (int) floor((strtotime($row->recorded_at) - $start->timestamp) / $bucket))
            ->map(fn ($rows) => [
                't' => strtotime($rows->last()->recorded_at) * 1000,
                ...collect($columns)->mapWithKeys(fn ($key) => [$key => ($v = $rows->whereNotNull($key)->avg($key)) === null ? null : round((float) $v, 2)])->all(),
            ])->values()->all();
    }

    /** @return array<string, mixed> Versi, ukuran database dan penyimpanan, dan pengunjung yang sedang membuka toko. */
    public function info(): array
    {
        $connection = DB::connection();
        try {
            $dbVersion = $connection->getServerVersion();
        } catch (Throwable) {
            $dbVersion = null;
        }
        try {
            $dbSize = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
                ? (int) DB::scalar('select sum(data_length + index_length) from information_schema.tables where table_schema = database()')
                : null;
        } catch (Throwable) {
            $dbSize = null;
        }

        return [
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'database' => trim($connection->getDriverName().' '.$dbVersion),
            'database_size' => $dbSize,
            'storage' => Cache::get(self::STORAGE_KEY),
            // Pengunjung unik (hash harian, tanpa IP) yang membuka halaman toko dalam 5 menit terakhir. Bot dan staf tidak dicatat.
            'online_visitors' => SiteVisit::query()->where('type', 'page')->where('created_at', '>=', now()->subMinutes(5))->distinct()->count('visitor'),
        ];
    }

    /**
     * Pemeriksaan CPU dan memori untuk Kesehatan sistem, sehingga `system:alert` ikut mengirim email dan lonceng.
     * Kosong bila belum ada cukup data 10 menit terakhir (staging, atau pencatat belum jalan; penjadwal diperiksa terpisah).
     *
     * @return list<array{key: string, label: string, status: string, detail: string}>
     */
    public function checks(): array
    {
        $recent = DB::table('server_metrics')->where('recorded_at', '>=', now()->subMinutes(10))
            ->selectRaw('count(*) as n, avg(cpu) as cpu, avg(memory) as memory')->first();

        if ($recent === null || $recent->n < 5) {
            return [];
        }

        return collect(['cpu' => 'CPU server', 'memory' => 'Memori server'])->map(function (string $label, string $key) use ($recent) {
            $value = (int) round((float) $recent->{$key});
            $status = $value >= self::BAD ? 'bad' : ($value >= self::WARN ? 'warn' : 'ok');

            return ['key' => $key, 'label' => $label, 'status' => $status, 'detail' => "Rata-rata {$value}% dalam 10 menit terakhir."];
        })->values()->all();
    }

    /** @return array{cpu: float, memory: float, swap: float|null, disk: float|null, load1: float, load5: float, load15: float} */
    private function sample(array $before, array $after): array
    {
        $total = $after[1] - $before[1];
        $mem = $this->meminfo();
        $load = array_map('floatval', array_slice(preg_split('/\s+/', trim((string) @file_get_contents($this->proc.'/loadavg'))), 0, 3)) + [0, 0, 0];
        $diskFree = @disk_free_space(base_path());
        $diskTotal = @disk_total_space(base_path());

        return [
            'cpu' => $total > 0 ? round(max(0, min(100, ($after[0] - $before[0]) / $total * 100)), 2) : 0.0,
            'memory' => ($mem['MemTotal'] ?? 0) > 0 ? round(($mem['MemTotal'] - ($mem['MemAvailable'] ?? $mem['MemFree'] ?? 0)) / $mem['MemTotal'] * 100, 2) : 0.0,
            'swap' => ($mem['SwapTotal'] ?? 0) > 0 ? round(($mem['SwapTotal'] - ($mem['SwapFree'] ?? 0)) / $mem['SwapTotal'] * 100, 2) : null,
            'disk' => $diskFree && $diskTotal ? round(($diskTotal - $diskFree) / $diskTotal * 100, 2) : null,
            'load1' => $load[0],
            'load5' => $load[1],
            'load15' => $load[2],
        ];
    }

    /** @return array{cores: int, memory_total: int, disk_total: int|null, uptime: int} Ukuran dalam byte, uptime dalam detik. */
    private function facts(): array
    {
        return [
            'cores' => max(1, preg_match_all('/^cpu\d+\s/m', (string) @file_get_contents($this->proc.'/stat'))),
            'memory_total' => ($this->meminfo()['MemTotal'] ?? 0) * 1024,
            'disk_total' => ($total = @disk_total_space(base_path())) ? (int) $total : null,
            'uptime' => (int) (float) @file_get_contents($this->proc.'/uptime'),
        ];
    }

    /** @return array{0: int, 1: int} Tik CPU sibuk dan total sejak boot (baris `cpu` /proc/stat; idle + iowait = menganggur). */
    private function cpuTicks(): array
    {
        preg_match('/^cpu\s+(.+)$/m', (string) @file_get_contents($this->proc.'/stat'), $m);
        $f = array_map('intval', preg_split('/\s+/', trim($m[1] ?? '')));
        $total = array_sum(array_slice($f, 0, 8));

        return [$total - ($f[3] ?? 0) - ($f[4] ?? 0), $total];
    }

    /** @return array<string, int> Nilai /proc/meminfo dalam kB. */
    private function meminfo(): array
    {
        preg_match_all('/^(\w+):\s+(\d+)/m', (string) @file_get_contents($this->proc.'/meminfo'), $m);

        return array_map('intval', array_combine($m[1], $m[2]));
    }

    private function folderSize(string $path): ?int
    {
        try {
            $size = 0;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                $size += $file->getSize();
            }

            return $size;
        } catch (Throwable) {
            return null;
        }
    }
}
