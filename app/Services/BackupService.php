<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Backup terenkripsi dan restore teruji (SEC-14, DATA-05, LOG-06).
 *
 * Backup: mysqldump --single-transaction (konsisten tanpa mengunci tabel InnoDB), arsip tar storage/app, lalu dienkripsi GPG ke
 * kunci publik. Server hanya memegang kunci publik, jadi server yang dibobol tidak bisa membuka backup lama. Berkas polos dihapus
 * sebelum apa pun keluar server; yang dikirim rclone ke Backblaze B2 hanya berkas .gpg dan manifest (jumlah baris dan checksum,
 * tanpa data pelanggan).
 *
 * Restore hanya ke database lain yang kosong dan folder di luar storage; database aktif tidak pernah disentuh.
 */
class BackupService
{
    public const STATUS_FILE = 'status.json';

    public function dir(): string
    {
        return rtrim((string) config('backup.path'), '/\\');
    }

    /**
     * Status backup terakhir untuk kartu Kesehatan sistem. Disimpan di berkas, bukan cache, supaya `cache:clear` saat deploy
     * tidak membuatnya tampak belum pernah backup.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $file = $this->dir().'/'.self::STATUS_FILE;

        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }

    /** @return array<string, mixed> manifest backup yang dibuat */
    public function run(bool $withFiles): array
    {
        $started = microtime(true);
        $now = CarbonImmutable::now();
        $name = $now->utc()->format('Ymd-His').($withFiles ? '-full' : '-db');
        $work = $this->dir().'/'.$name;
        $encrypted = false;

        try {
            $this->assertConfigured();
            File::ensureDirectoryExists($work, 0700);

            $artifacts = ['database' => $this->encrypt($this->dumpDatabase($work))];
            if ($withFiles) {
                $artifacts['storage'] = $this->encrypt($this->archiveStorage($work));
            }

            $manifest = [
                'name' => $name,
                'created_at' => $now->toIso8601String(),
                'app_env' => app()->environment(),
                'database_driver' => DB::connection()->getDriverName(),
                'database_version' => DB::connection()->getServerVersion(),
                'files' => $artifacts,
                'table_counts' => $this->tableCounts(DB::connection()),
                'duration_seconds' => null,
            ];
            $manifest['duration_seconds'] = round(microtime(true) - $started, 1);
            file_put_contents($work.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $encrypted = true;

            // Salinan Minggu (jam toko) yang memuat berkas juga dikirim ke weekly/, disimpan lebih lama oleh lifecycle bucket.
            $weekly = $withFiles && $now->setTimezone('Asia/Jakarta')->isSunday();
            try {
                $offsite = $this->upload($work, $name, $weekly);
            } catch (Throwable $e) {
                throw new RuntimeException("Unggah off-site gagal; salinan terenkripsi tetap di server ($name). ".$e->getMessage(), 0, $e);
            }

            $this->writeStatus([
                'last_success_at' => $now->toIso8601String(),
                'last_database_at' => $now->toIso8601String(),
                ...($withFiles ? ['last_files_at' => $now->toIso8601String()] : []),
                'last_name' => $name,
                'last_size_bytes' => array_sum(array_column($artifacts, 'bytes')),
                'last_duration_seconds' => $manifest['duration_seconds'],
                'offsite' => $offsite,
            ]);

            $this->ping();
            $this->pruneLocal();

            return $manifest;
        } catch (Throwable $e) {
            // Gagal sebelum semua berkas terenkripsi: buang sisa (bisa berisi dump polos). Gagal saat unggah: salinan .gpg dan
            // manifest disimpan untuk diunggah ulang atau dipulihkan; dibuang pruneLocal setelah keep_local_days.
            if (! $encrypted) {
                File::deleteDirectory($work);
            }
            $this->writeStatus(['last_failure_at' => $now->toIso8601String(), 'last_error' => $this->short($e->getMessage())]);
            Log::error('Backup gagal: '.$this->short($e->getMessage()));

            throw $e;
        }
    }

    /**
     * Pulihkan backup ke database lain yang kosong (dan opsional folder berkas baru), lalu periksa hasilnya.
     *
     * @param  callable(string): void  $say
     * @return array{ok: bool, seconds: float, checks: list<array{check: string, ok: bool, detail: string}>}
     */
    public function restore(string $manifestPath, string $database, ?string $filesTo, callable $say): array
    {
        $started = microtime(true);
        $manifest = json_decode((string) @file_get_contents($manifestPath), true);
        if (! is_array($manifest) || empty($manifest['files']['database'])) {
            throw new RuntimeException('Manifest tidak terbaca: '.$manifestPath);
        }
        $source = dirname($manifestPath);

        $live = config('database.connections.'.config('database.default'));
        if ($database === ($live['database'] ?? null)) {
            throw new RuntimeException('Database tujuan sama dengan database aktif. Restore hanya ke database terpisah yang kosong.');
        }
        if (! preg_match('/^[A-Za-z0-9_]{1,64}$/', $database)) {
            throw new RuntimeException('Nama database tujuan tidak sah.');
        }
        if ($filesTo !== null) {
            $this->assertSafeFilesTarget($filesTo);
        }

        foreach ($manifest['files'] as $kind => $file) {
            $path = $source.'/'.$file['name'];
            if (! is_file($path) || hash_file('sha256', $path) !== $file['sha256']) {
                throw new RuntimeException("Checksum $kind tidak cocok atau berkas hilang: {$file['name']}");
            }
        }
        $say('Checksum cocok.');

        config(['database.connections.backup_restore' => [...$live, 'database' => $database]]);
        DB::purge('backup_restore');
        $target = DB::connection('backup_restore');
        if ($target->getSchemaBuilder()->getTableListing($database) !== []) {
            throw new RuntimeException("Database $database tidak kosong. Buat database baru yang kosong untuk uji restore.");
        }

        $temp = $this->dir().'/restore-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($temp, 0700);

        try {
            $sql = $this->decrypt($source.'/'.$manifest['files']['database']['name'], $temp.'/database.sql.gz');
            $this->importDatabase($sql, $database, $temp);
            $say('Database dipulihkan ke '.$database.'.');

            if ($filesTo !== null && isset($manifest['files']['storage'])) {
                $tar = $this->decrypt($source.'/'.$manifest['files']['storage']['name'], $temp.'/storage.tar.gz');
                File::ensureDirectoryExists($filesTo, 0700);
                $this->process([config('backup.binaries.tar'), '-xzf', basename($tar), '-C', $filesTo], dirname($tar));
                $say('Berkas dipulihkan ke '.$filesTo.'.');
            }

            $checks = $this->verify($target, $manifest, $filesTo);
        } finally {
            File::deleteDirectory($temp);
            DB::purge('backup_restore');
        }

        return ['ok' => collect($checks)->every('ok'), 'seconds' => round(microtime(true) - $started, 1), 'checks' => $checks];
    }

    /** @return list<array{check: string, ok: bool, detail: string}> */
    private function verify(Connection $target, array $manifest, ?string $filesTo): array
    {
        $checks = [];
        $counts = $this->tableCounts($target);
        foreach ($manifest['table_counts'] as $table => $expected) {
            $actual = $counts[$table] ?? null;
            $checks[] = ['check' => "baris $table", 'ok' => $actual === $expected, 'detail' => "backup $expected, hasil ".($actual ?? 'tidak ada')];
        }

        $files = count(glob(database_path('migrations/*.php')) ?: []);
        $ran = $target->getSchemaBuilder()->hasTable('migrations') ? $target->table('migrations')->count() : 0;
        $checks[] = ['check' => 'migrasi', 'ok' => $ran === $files, 'detail' => "$ran tercatat, $files berkas di kode".($ran < $files ? ' (ada yang belum jalan: kode lebih baru dari backup)' : '')];

        $order = $target->getSchemaBuilder()->hasTable('orders') ? $target->table('orders')->orderByDesc('id')->first(['id']) : null;
        $items = $order ? $target->table('order_items')->where('order_id', $order->id)->count() : 0;
        $checks[] = ['check' => 'pesanan contoh', 'ok' => $order === null || $items > 0, 'detail' => $order ? "pesanan terakhir #$order->id punya $items item" : 'belum ada pesanan'];

        if ($filesTo !== null) {
            $paths = $target->getSchemaBuilder()->hasTable('product_images') ? $target->table('product_images')->orderByDesc('id')->limit(5)->pluck('path') : collect();
            $readable = $paths->filter(fn (string $path) => @getimagesize($filesTo.'/public/'.ltrim($path, '/')) !== false)->count();
            $checks[] = ['check' => 'gambar produk', 'ok' => $readable === $paths->count(), 'detail' => "$readable dari {$paths->count()} gambar terbaru terbaca"];
        }

        return $checks;
    }

    private function assertConfigured(): void
    {
        $key = (string) config('backup.gpg_public_key');
        if ($key === '' || ! is_file($key)) {
            throw new RuntimeException('BACKUP_GPG_PUBLIC_KEY belum diisi atau berkasnya tidak ada. Backup tidak dibuat tanpa enkripsi.');
        }
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Backup hanya mendukung MySQL atau MariaDB.');
        }
    }

    private function dumpDatabase(string $work): string
    {
        $defaults = $this->defaultsFile($work, config('database.connections.'.config('database.default')));
        $sql = $work.'/database.sql';

        try {
            // --no-tablespaces: user database cPanel tidak punya hak PROCESS. Routine dan trigger ikut supaya restore lengkap.
            $this->process([
                config('backup.binaries.mysqldump'), '--defaults-extra-file='.$defaults, '--single-transaction', '--quick',
                '--no-tablespaces', '--routines', '--triggers', '--hex-blob', '--default-character-set=utf8mb4',
                '--result-file='.$sql, (string) config('database.connections.'.config('database.default').'.database'),
            ]);
        } finally {
            @unlink($defaults);
        }

        return $this->gzip($sql);
    }

    private function archiveStorage(string $work): string
    {
        $dirs = array_values(array_filter(config('backup.storage_dirs'), fn (string $dir) => is_dir(storage_path('app/'.$dir))));
        $tar = $work.'/storage.tar.gz';
        // Nama arsip relatif (cwd = folder kerja) supaya GNU tar di Windows tidak menganggap "C:" sebagai host jarak jauh.
        $this->process([config('backup.binaries.tar'), '-czf', basename($tar), '-C', storage_path('app'), ...$dirs], $work);

        return $tar;
    }

    /** @return array{name: string, bytes: int, sha256: string} */
    private function encrypt(string $plain): array
    {
        $encrypted = $plain.'.gpg';

        try {
            $this->process([
                config('backup.binaries.gpg'), '--batch', '--yes', '--trust-model', 'always', '--compress-algo', 'none',
                '--recipient-file', (string) config('backup.gpg_public_key'), '--output', $encrypted, '--encrypt', $plain,
            ]);
        } finally {
            @unlink($plain);
        }

        return ['name' => basename($encrypted), 'bytes' => filesize($encrypted), 'sha256' => hash_file('sha256', $encrypted)];
    }

    private function decrypt(string $encrypted, string $output): string
    {
        // Kunci privat ada di mesin yang menjalankan restore (bukan server produksi); gpg-agent meminta passphrase-nya.
        $this->process([config('backup.binaries.gpg'), '--batch', '--yes', '--output', $output, '--decrypt', $encrypted], null, 3600, true);

        return $output;
    }

    private function importDatabase(string $gz, string $database, string $temp): void
    {
        $defaults = $this->defaultsFile($temp, [...config('database.connections.'.config('database.default')), 'database' => $database]);
        $input = fopen('compress.zlib://'.$gz, 'rb');

        try {
            $process = new Process([config('backup.binaries.mysql'), '--defaults-extra-file='.$defaults, '--default-character-set=utf8mb4', $database]);
            $process->setTimeout(3600)->setInput($input)->run();
            if (! $process->isSuccessful()) {
                throw new RuntimeException('Impor database gagal: '.$this->short($process->getErrorOutput()));
            }
        } finally {
            fclose($input);
            @unlink($defaults);
        }
    }

    private function upload(string $work, string $name, bool $weekly): bool
    {
        $remote = rtrim((string) config('backup.rclone_remote'), '/');
        if ($remote === '') {
            return false;
        }

        // --no-check-dest: kunci B2 hanya-tulis tidak boleh membaca tujuan. rclone tetap mencocokkan hash tiap berkas setelah unggah.
        // --multi-thread-streams 0: unggah multi-thread (berkas > 256 MB) memeriksa hasil dengan HEAD, yang ditolak kunci hanya-tulis
        // (401), lalu rclone mengunggah ulang tanpa henti (uji 30 Nov 2026). Unggah multipart bawaan B2 tetap dipakai dan dicek hash-nya.
        foreach (array_filter(['daily', $weekly ? 'weekly' : null]) as $prefix) {
            $this->process([config('backup.binaries.rclone'), 'copy', '--no-check-dest', '--multi-thread-streams', '0', '--retries', '3', $work, "$remote/$prefix/$name"], null, (int) config('backup.upload_timeout'));
        }

        return true;
    }

    private function ping(): void
    {
        $url = (string) config('backup.heartbeat_url');
        if ($url === '') {
            return;
        }

        try {
            Http::timeout(10)->get($url);
        } catch (Throwable) {
            // Ping gagal tidak membatalkan backup yang sudah aman; Better Stack akan memberi peringatan karena ping tidak datang.
            Log::warning('Ping heartbeat backup gagal.');
        }
    }

    private function pruneLocal(): void
    {
        $cutoff = now()->subDays((int) config('backup.keep_local_days'))->getTimestamp();
        foreach ([...(glob($this->dir().'/*-db', GLOB_ONLYDIR) ?: []), ...(glob($this->dir().'/*-full', GLOB_ONLYDIR) ?: [])] as $dir) {
            if (filemtime($dir) < $cutoff) {
                File::deleteDirectory($dir);
            }
        }
    }

    /** @return array<string, int> */
    private function tableCounts(Connection $connection): array
    {
        $schema = $connection->getSchemaBuilder();

        return collect(config('backup.counted_tables'))
            ->filter(fn (string $table) => $schema->hasTable($table))
            ->mapWithKeys(fn (string $table) => [$table => $connection->table($table)->count()])
            ->all();
    }

    private function assertSafeFilesTarget(string $path): void
    {
        $storage = realpath(storage_path()) ?: storage_path();
        $parent = realpath(dirname($path));
        $full = $parent ? $parent.DIRECTORY_SEPARATOR.basename($path) : $path;
        if ($parent === false || str_starts_with(strtolower($full), strtolower($storage))) {
            throw new RuntimeException('Folder tujuan berkas harus ada induknya dan di luar folder storage aplikasi.');
        }
        if (is_dir($path) && (new \FilesystemIterator($path))->valid()) {
            throw new RuntimeException('Folder tujuan berkas tidak kosong.');
        }
    }

    /** Kredensial lewat berkas opsi 0600, bukan argumen, supaya password tidak terlihat di daftar proses. */
    private function defaultsFile(string $dir, array $connection): string
    {
        $quote = fn ($value) => '"'.addcslashes((string) $value, '\\"').'"';
        $lines = ['[client]', 'user='.$quote($connection['username'] ?? ''), 'password='.$quote($connection['password'] ?? '')];
        if (! empty($connection['unix_socket'])) {
            $lines[] = 'socket='.$quote($connection['unix_socket']);
        } else {
            $lines[] = 'host='.$quote($connection['host'] ?? '127.0.0.1');
            $lines[] = 'port='.(int) ($connection['port'] ?? 3306);
        }

        $file = $dir.'/.my-'.bin2hex(random_bytes(4)).'.cnf';
        touch($file);
        chmod($file, 0600);
        file_put_contents($file, implode("\n", $lines)."\n");

        return $file;
    }

    private function gzip(string $file): string
    {
        $in = fopen($file, 'rb');
        $out = gzopen($file.'.gz', 'wb6');
        while (! feof($in)) {
            gzwrite($out, (string) fread($in, 1024 * 1024));
        }
        fclose($in);
        gzclose($out);
        unlink($file);

        return $file.'.gz';
    }

    private function process(array $command, ?string $cwd = null, int $timeout = 3600, bool $tty = false): void
    {
        $process = new Process($command, $cwd);
        $process->setTimeout($timeout);
        if ($tty && Process::isTtySupported() && app()->runningInConsole() && ! app()->runningUnitTests()) {
            $process->setTty(true);
        }
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(basename((string) $command[0]).' gagal: '.$this->short($process->getErrorOutput() ?: $process->getOutput()));
        }
    }

    /** Satu baris pendek untuk log dan status: tanpa isi dump atau data pelanggan. */
    private function short(string $message): string
    {
        return mb_strimwidth(trim(strtok($message, "\n") ?: $message), 0, 200, '...');
    }

    /** @param  array<string, mixed>  $changes */
    private function writeStatus(array $changes): void
    {
        File::ensureDirectoryExists($this->dir(), 0700);
        file_put_contents($this->dir().'/'.self::STATUS_FILE, json_encode([...$this->status(), ...$changes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
