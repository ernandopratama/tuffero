<?php

use App\Jobs\AkcWeeklyResearch;
use App\Jobs\QueueHeartbeat;
use App\Jobs\SyncSeoData;
use App\Models\AuditLog;
use App\Models\CartSnapshot;
use App\Models\LoginFailure;
use App\Models\Order;
use App\Models\PrivacyRequest;
use App\Models\PushSubscription;
use App\Models\Shipment;
use App\Models\SiteVisit;
use App\Models\User;
use App\Models\WebhookRejection;
use App\Notifications\Channels\WebPushChannel;
use App\Notifications\SystemAlert;
use App\Notifications\WeeklyVisitorReport;
use App\Rules\StaffPassword;
use App\Services\ApprovalService;
use App\Services\BackupService;
use App\Services\CancellationService;
use App\Services\ComplaintService;
use App\Services\IntegrationHealthService;
use App\Services\MarketingReminderService;
use App\Services\MfaService;
use App\Services\OrderExpiryService;
use App\Services\ProductReviewService;
use App\Services\RefundReturnService;
use App\Services\RefundService;
use App\Services\ServerMetrics;
use App\Services\Shipping\DeliveryProofService;
use App\Services\Social\SocialConnectionService;
use App\Services\SupportChatService;
use App\Services\SystemHealthService;
use App\Services\VideoRetentionService;
use App\Services\VisitorReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\DevCommands;
use Illuminate\Foundation\Inspiring;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Minishlink\WebPush\VAPID;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// `composer dev` di Windows: `php artisan serve` hanya satu proses, sehingga preconnect browser menahan semua request.
// Bila skrip Nginx lokal ada (%USERPROFILE%\tuffero-nginx\serve.ps1), proses "server" memakai Nginx + PHP-CGI.
// Tanpa skrip itu (komputer lain, Linux, CI), `php artisan serve` bawaan tetap dipakai.
$nginxServe = app()->environment('local') && getenv('USERPROFILE') ? getenv('USERPROFILE').'\tuffero-nginx\serve.ps1' : null;
if ($nginxServe && is_file($nginxServe)) {
    DevCommands::register('powershell -NoProfile -ExecutionPolicy Bypass -File "'.$nginxServe.'"', 'server');
}

// Quick tunnel Cloudflare untuk menerima notifikasi Midtrans, DOKU, dan Biteship sandbox di laptop. Hanya lokal; alamat berganti tiap dijalankan.
$cloudflared = app()->environment('local')
    ? (new ExecutableFinder)->find('cloudflared', null, ['C:\Program Files (x86)\cloudflared', 'C:\Program Files\cloudflared'])
    : null;

Artisan::command('dev:tunnel {--port=8000}', function () use ($cloudflared) {
    if (! $cloudflared) {
        $this->error('cloudflared tidak ditemukan atau APP_ENV bukan local.');

        return 1;
    }

    $shown = false;
    $process = new Process([$cloudflared, 'tunnel', '--no-autoupdate', '--url', 'http://127.0.0.1:'.$this->option('port')]);
    $process->setTimeout(null);

    $tunnelFile = IntegrationHealthService::tunnelFile();

    $process->run(function (string $type, string $output) use (&$shown, $tunnelFile) {
        if (! $shown && preg_match('~https://[a-z0-9-]+\.trycloudflare\.com~', $output, $match)) {
            $shown = true;
            // Dibaca halaman Pengaturan (bagian Integrasi) supaya alamat webhook yang tampil di sana sama dengan tunnel ini.
            file_put_contents($tunnelFile, $match[0]);
            $this->newLine();
            $this->info('Tunnel aktif. Isi Payment notification URL di dashboard Midtrans Sandbox dengan:');
            $this->line('  <options=bold>'.$match[0].'/api/v1/webhooks/midtrans</>');
            $this->newLine();
            $this->info('Notification URL DOKU Sandbox:');
            $this->line('  <options=bold>'.$match[0].'/api/v1/webhooks/doku</>');
            $this->newLine();
            $this->info('Webhook Biteship (dashboard Biteship, isi rahasia sama dengan BITESHIP_WEBHOOK_SECRET di header X-Biteship-Secret):');
            $this->line('  <options=bold>'.$match[0].'/api/v1/webhooks/biteship</>');
            $this->newLine();
        }

        // Selain alamat, hanya galat yang ditampilkan supaya tab tidak penuh log.
        foreach (preg_split('/\R/', $output) as $line) {
            if (str_contains($line, ' ERR ')) {
                $this->line($line);
            }
        }
    });

    @unlink($tunnelFile);

    return $process->getExitCode();
})->purpose('Run a Cloudflare quick tunnel and print the webhook URLs (local only)');

if ($cloudflared) {
    DevCommands::artisan('dev:tunnel', 'tunnel');
}

// `composer dev` bawaan hanya menjalankan queue:listen. Tanpa penjadwal, detak di Pengaturan tidak pernah muncul, pesanan
// tidak kedaluwarsa, dan job QueueHeartbeat tidak pernah dikirim ke antrean. Hanya lokal: di server dev dan production
// penjadwal berjalan dari cron `schedule:run` (lihat docs/infrastructure/ENVIRONMENT_AND_DEPLOYMENT.md bagian 4b).
if (app()->environment('local')) {
    DevCommands::artisan('schedule:work', 'schedule');
}

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Foto bukti terima kurir (D-234). Dengan nomor pesanan: satu pesanan. Tanpa nomor: susulan semua yang diterima 7 hari
// terakhir dan belum punya foto (job habis percobaan, atau kurir terlambat mengunggah).
Artisan::command('shipments:fetch-proof {order? : Nomor pesanan, mis. TF2612-235504}', function (DeliveryProofService $proofs) {
    if (! $this->argument('order')) {
        $missing = Shipment::where('provider', 'biteship')->where('status', 'delivered')->whereNotNull('provider_order_id')
            ->whereNull('delivery_proofs')->where('delivered_at', '>=', now()->subDays(7))->get();
        $stored = $missing->filter(fn (Shipment $shipment) => rescue(fn () => $proofs->fetch($shipment), report: false) === 'stored');
        $this->info($stored->count().' dari '.$missing->count().' pengiriman mendapat foto bukti.');

        return 0;
    }

    $shipment = Order::where('order_number', (string) $this->argument('order'))->first()?->shipment;

    if (! $shipment) {
        $this->error('Pesanan atau pengirimannya tidak ditemukan.');

        return 1;
    }

    $result = $proofs->fetch($shipment);
    $this->info(match ($result) {
        'stored' => 'Tersimpan '.count((array) $shipment->fresh()->delivery_proofs).' foto bukti.',
        'pending' => 'Biteship belum punya foto bukti untuk pesanan ini.',
        'none' => 'Ada tautan foto, tetapi tidak satu pun bisa disimpan (lihat log: host atau format).',
        default => 'Dilewati: bukan Biteship, belum delivered, atau foto sudah tersimpan.',
    });

    return 0;
})->purpose('Fetch courier proof-of-delivery photos (D-234)');

Schedule::command('shipments:fetch-proof')->hourly()->withoutOverlapping();

Artisan::command('orders:expire', function (OrderExpiryService $expiry, CancellationService $cancellations) {
    $this->info($cancellations->retryRequested().' pembatalan tertunda selesai.');
    $this->info($expiry->expireDue().' pesanan ditutup.');
})->purpose('Close unpaid orders past their deadline and release their stock');

Schedule::command('orders:expire')->everyMinute()->withoutOverlapping();

// Detak untuk halaman Pengaturan: penjadwal menulis waktu tiap menit, dan worker antrean menulisnya lewat job tiap 5 menit.
Schedule::call(fn () => Cache::put(SystemHealthService::SCHEDULER_KEY, now()->timestamp, now()->addDay()))->name('system:scheduler-heartbeat')->everyMinute();
Schedule::job(new QueueHeartbeat)->everyFiveMinutes();

Artisan::command('cancellations:remind', function (CancellationService $cancellations) {
    $this->info($cancellations->remindOverdue().' pengingat pembatalan dikirim.');
})->purpose('Notify staff about cancellation requests past their process deadline (once per request)');

// D-239: resi retur yang tidak diambil kurir dibatalkan di Biteship, lalu Admin Toko bisa menerbitkan yang baru.
Schedule::call(fn () => app(RefundReturnService::class)->expireDue())->name('refund-returns:expire')->hourly()->withoutOverlapping();
// D-270: pengingat batas kirim balik, lalu pembatalan bila barang tidak dikirim.
Schedule::call(fn () => app(RefundReturnService::class)->closeOverdue())->name('refund-returns:close-overdue')->hourly()->withoutOverlapping();
Schedule::command('cancellations:remind')->hourly()->withoutOverlapping();
// D-282: laporan pelanggan yang belum ditanggapi CS sampai batasnya; sekali per laporan, form tidak terbuka sendiri.
Schedule::call(fn () => app(ComplaintService::class)->remindOverdue())->name('complaints:remind')->hourly()->withoutOverlapping();
// D-283: chat CS yang belum dibalas 10 menit pada jam buka, ditutup setelah 3 hari sepi, dan dihapus 75 hari setelah ditutup.
Schedule::call(fn () => app(SupportChatService::class)->remindWaiting())->name('support-chats:remind')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(SupportChatService::class)->closeIdle())->name('support-chats:close-idle')->hourly()->withoutOverlapping();
Schedule::call(fn () => app(SupportChatService::class)->prune())->name('support-chats:prune')->daily()->withoutOverlapping();
// D-244: foto dan video bukti refund dihapus 75 hari setelah pengajuan tertutup.
Schedule::call(fn () => app(RefundService::class)->pruneEvidence())->name('refund-evidence:prune')->daily()->withoutOverlapping();

Artisan::command('reviews:remind', function (ProductReviewService $reviews) {
    $this->info($reviews->remindDue().' pengingat ulasan dikirim.');
})->purpose('Email customers once per order, 1 to 7 days after completion, to review items they have not reviewed yet');

Schedule::command('reviews:remind')->hourly()->withoutOverlapping();

Artisan::command('reviews:auto-rate', function (ProductReviewService $reviews) {
    $this->info($reviews->autoRateDue().' penilaian otomatis dibuat.');
})->purpose('Create unpublished 5-star ratings 3 days after completion for items the customer has not reviewed (D-241)');

Schedule::command('reviews:auto-rate')->hourly()->withoutOverlapping();

Artisan::command('marketing:remind', function (MarketingReminderService $reminders) {
    $this->info($reminders->remind().' jenis pengingat draf konten dikirim.');
})->purpose('Notify the marketing team about approved drafts due tomorrow and the owner about drafts waiting too long (once per day)');

// 08.00 WIB; hari dihitung menurut jam toko. Pengingat Telegram untuk grup tim dikirim Hermes (D-079), bukan Laravel.
Schedule::command('marketing:remind')->dailyAt('08:00')->timezone('Asia/Jakarta')->withoutOverlapping();

// Riset AI mingguan @alurkisahcerita (D-188), Senin 07.00 WIB lewat antrean. Dilewati bila AI mati atau Profil Niche kosong.
Schedule::job(new AkcWeeklyResearch)->weeklyOn(1, '07:00')->timezone('Asia/Jakarta')->name('akc:weekly-research')->withoutOverlapping();

// Data Google untuk dashboard SEO (D-152 Fase 2), 03.00 WIB lewat antrean. Tanpa kunci Google di server, pekerjaan ini langsung selesai
// tanpa memanggil siapa pun. Data Search Console tertinggal 2 sampai 3 hari, jadi sekali sehari cukup.
Schedule::job(new SyncSeoData)->dailyAt('03:00')->timezone('Asia/Jakarta')->name('seo:sync')->withoutOverlapping();

// Angka akun Instagram dan TikTok dari API resmi (OQ-31, D-216): catatan harian kemarin, `source` = api. Tanpa koneksi
// tidak melakukan apa-apa. Catatan manual tim untuk hari yang sama tidak ditimpa.
Artisan::command('social:sync {--date= : Tanggal Y-m-d (bawaan: kemarin, WIB)}', function (SocialConnectionService $connections) {
    $day = $this->option('date') ? CarbonImmutable::parse($this->option('date'), 'Asia/Jakarta') : CarbonImmutable::now('Asia/Jakarta')->subDay();
    foreach ($connections->syncAll($day->startOfDay()) as $platform => $result) {
        $this->line("{$platform}: {$result}");
    }
})->purpose('Ambil angka akun Instagram dan TikTok dari API resmi');
Schedule::command('social:sync')->dailyAt('06:00')->timezone('Asia/Jakarta')->withoutOverlapping();

Artisan::command('notifications:prune', function () {
    // Sudah dibaca disimpan 30 hari; belum dibaca 90 hari supaya tidak terlewat.
    $read = DatabaseNotification::whereNotNull('read_at')->where('created_at', '<', now()->subDays(30))->delete();
    $unread = DatabaseNotification::whereNull('read_at')->where('created_at', '<', now()->subDays(90))->delete();
    $this->info('Notifikasi dihapus: '.($read + $unread).'.');
})->purpose('Delete old notifications (read after 30 days, unread after 90 days)');

Schedule::command('notifications:prune')->daily();

// Web Push admin (D-202): kunci VAPID dibuat sekali per lingkungan lalu disalin ke .env. Kunci privat hanya dicetak ke terminal.
Artisan::command('webpush:vapid', function () {
    if (filled(config('services.webpush.public_key'))) {
        $this->warn('Kunci VAPID sudah ada di .env. Mengganti kunci membuat semua staf harus mengaktifkan notifikasi lagi.');
        if (! $this->confirm('Tetap buat kunci baru?')) {
            return;
        }
    }
    $keys = VAPID::createVapidKeys();
    $this->line('Salin ke .env server (jangan commit):');
    $this->line('WEBPUSH_VAPID_PUBLIC_KEY='.$keys['publicKey']);
    $this->line('WEBPUSH_VAPID_PRIVATE_KEY='.$keys['privateKey']);
    $this->line('Lalu jalankan php artisan config:cache bila konfigurasi di-cache.');
})->purpose('Generate VAPID keys for admin Web Push (D-202)');

// Perangkat yang tidak menerima push 90 hari (HP hilang, browser dihapus) dibuang.
Schedule::call(fn () => PushSubscription::where(fn ($q) => $q->where('last_used_at', '<', now()->subDays(90))->orWhere(fn ($q) => $q->whereNull('last_used_at')->where('updated_at', '<', now()->subDays(90))))->delete())->name('push-subscriptions:prune')->daily();

Artisan::command('videos:prune', function (VideoRetentionService $retention) {
    $done = $retention->prune();
    $this->info("Preview dihapus: {$done['previews']}. Final dihapus: {$done['finals']}. Pemberitahuan bahan: {$done['notices']}. Bahan dihapus: {$done['assets']}.");
})->purpose('Delete old video previews, finals after 60 days, and Studio assets 7 days after the final (D-170)');

// 02.30 WIB, sebelum sinkron SEO; masa simpan di config/marketing.php.
Schedule::command('videos:prune')->dailyAt('02:30')->timezone('Asia/Jakarta')->withoutOverlapping();
// Job gagal menyimpan payload (alamat email penerima); 7 hari cukup untuk diselidiki.
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::call(fn () => LoginFailure::where('created_at', '<', now()->subDays(LoginFailure::KEEP_DAYS))->delete())->name('login-failures:prune')->daily();
// D-176: riwayat masuk dan keluar staf disimpan 90 hari; entri audit lain tidak disentuh.
Schedule::call(fn () => AuditLog::whereIn('action', AuditLog::LOGIN_ACTIONS)->where('created_at', '<', now()->subDays(AuditLog::LOGIN_KEEP_DAYS))->delete())->name('audit-logins:prune')->daily();
Schedule::call(fn () => WebhookRejection::where('created_at', '<', now()->subDays(WebhookRejection::KEEP_DAYS))->delete())->name('webhook-rejections:prune')->daily();

// D-184: statistik pengunjung. Tujuh hari terakhir direkap ulang tiap malam supaya pesanan yang baru dibayar setelah tengah malam
// ikut terhitung di hari kunjungannya. Data mentah 90 hari, batas akses 14 hari, salinan keranjang 90 hari tanpa perubahan.
Artisan::command('visitors:rollup {--days=7}', function (VisitorReport $report) {
    $rows = 0;
    for ($i = (int) $this->option('days'); $i >= 1; $i--) {
        $rows += $report->rollup(now(VisitorReport::TZ)->subDays($i)->toDateString());
    }

    $cutoff = now()->subDays(SiteVisit::KEEP_DAYS);
    $deleted = SiteVisit::where('created_at', '<', $cutoff)->delete()
        + DB::table('rate_limit_hits')->where('date', '<', now(VisitorReport::TZ)->subDays(14)->toDateString())->delete()
        + CartSnapshot::where('updated_at', '<', now()->subDays(CartSnapshot::KEEP_DAYS))->delete();
    $this->info("Rekap: {$rows} baris. Data lama dihapus: {$deleted}.");
})->purpose('Summarize storefront visits per WIB day and delete old raw visits, rate-limit hits, and idle cart snapshots (D-184)');

Schedule::command('visitors:rollup')->dailyAt('00:15')->timezone('Asia/Jakarta')->withoutOverlapping();

Artisan::command('visitors:weekly-report', function (VisitorReport $report) {
    $week = $report->weekly(now(VisitorReport::TZ)->startOfWeek()->subWeek()->toImmutable());
    $staff = User::role(['super-admin', 'owner', 'store-admin'])->where('is_active', true)->get();
    Notification::send($staff, new WeeklyVisitorReport($week));
    $this->info('Laporan mingguan dikirim ke '.$staff->count().' staf.');
})->purpose('Email last week\'s visitor summary to active Super Admins, Owners, and Store Admins (D-184)');

Schedule::command('visitors:weekly-report')->weeklyOn(1, '08:00')->timezone('Asia/Jakarta')->withoutOverlapping();

// D-186: permintaan persetujuan yang tidak diputuskan dalam 72 jam batal otomatis.
Schedule::call(fn () => app(ApprovalService::class)->expireDue())->name('approvals:expire')->hourly();
// D-186: salinan data pribadi dihapus dari disk setelah masa unduh 7 hari.
Schedule::call(function () {
    PrivacyRequest::whereNotNull('export_path')->where('export_expires_at', '<', now())->each(function (PrivacyRequest $request) {
        Storage::disk('local')->delete($request->export_path);
        $request->update(['export_path' => null]);
    });
})->name('privacy-exports:prune')->daily();

// Backup terenkripsi (SEC-14). Disetujui 30 Nov 2026: database tiap 6 jam (RPO 6 jam), database + berkas tiap 03.15 WIB.
// Langkah server (kunci publik GPG, rclone, Better Stack): docs/infrastructure/DEPLOYMENT_RUNBOOK.md bagian Backup dan Restore.
Artisan::command('backup:run {--files : Sertakan arsip storage/app (gambar, video, unggahan)}', function (BackupService $backups) {
    try {
        $manifest = $backups->run((bool) $this->option('files'));
    } catch (Throwable $e) {
        $this->error('Backup gagal: '.$e->getMessage());

        return 1;
    }

    $bytes = array_sum(array_column($manifest['files'], 'bytes'));
    $offsite = ($backups->status()['offsite'] ?? false) ? 'ya' : 'tidak (BACKUP_RCLONE_REMOTE kosong)';
    $this->info(sprintf('Backup %s selesai: %.1f MB terenkripsi, %s detik, off-site: %s.', $manifest['name'], $bytes / 1048576, $manifest['duration_seconds'], $offsite));

    return 0;
})->purpose('Dump the database (and with --files the storage folder), encrypt with GPG, and copy off-site with rclone');

// Kunci tumpang tindih 240 menit: lebih lama dari batas unggah 3 jam (BACKUP_UPLOAD_TIMEOUT), supaya backup berikutnya tidak mulai di tengah unggahan.
Schedule::command('backup:run')->cron('0 0,6,12,18 * * *')->timezone('Asia/Jakarta')->withoutOverlapping(240);
Schedule::command('backup:run --files')->dailyAt('03:15')->timezone('Asia/Jakarta')->withoutOverlapping(240);

Artisan::command('backup:restore {manifest : Path manifest.json di folder backup yang sudah diunduh} {--database= : Database KOSONG tujuan, bukan database aktif} {--files-to= : Folder kosong di luar storage untuk berkas}', function (BackupService $backups) {
    $database = (string) $this->option('database');
    if ($database === '') {
        $this->error('Isi --database dengan database kosong yang terpisah.');

        return 1;
    }

    try {
        $report = $backups->restore((string) $this->argument('manifest'), $database, $this->option('files-to') ?: null, fn (string $line) => $this->line($line));
    } catch (Throwable $e) {
        $this->error('Restore gagal: '.$e->getMessage());

        return 1;
    }

    $this->table(['Pemeriksaan', 'Hasil', 'Rincian'], array_map(fn (array $check) => [$check['check'], $check['ok'] ? 'OK' : 'GAGAL', $check['detail']], $report['checks']));
    $this->line("Waktu restore: {$report['seconds']} detik.");

    return $report['ok'] ? 0 : 1;
})->purpose('Restore a backup into a separate empty database (never the live one) and verify row counts, migrations, an order, and images');

// Peringatan aktif: email + lonceng ke Super Admin saat pemeriksaan Kesehatan sistem baru menjadi Bermasalah, sekali per masalah.
// Bila penjadwal sendiri mati, perintah ini ikut mati; itu ditangkap monitor uptime Better Stack lewat /api/v1/health.
Artisan::command('system:alert', function (SystemHealthService $health) {
    $bad = collect($health->checks(absoluteTimes: true))->where('status', 'bad')->keyBy('key');
    $new = $bad->except(Cache::get('system:alerted', []));

    if ($new->isNotEmpty()) {
        $admins = User::role('super-admin')->where('is_active', true)->get();
        // Satu email untuk semua masalah; di lonceng dan push satu notifikasi per masalah supaya rinciannya tidak terpotong (D-258).
        Notification::sendNow($admins, new SystemAlert($new->values()->all()), ['mail']);
        foreach ($new as $check) {
            Notification::sendNow($admins, new SystemAlert([$check]), ['database', WebPushChannel::class]);
        }
    }

    Cache::forever('system:alerted', $bad->keys()->all());
    $this->info($new->isEmpty() ? 'Tidak ada masalah baru.' : 'Peringatan dikirim: '.$new->keys()->implode(', ').'.');
})->purpose('Email Super Admins when a system health check turns bad (backup, disk, scheduler, queue, errors)');

Schedule::command('system:alert')->everyTenMinutes()->withoutOverlapping();

// D-213: pemakaian server dari /proc (CPU, memori, swap, disk, load) untuk halaman Sistem dan Server. Berjalan ~55 detik:
// sampel tiap 5 detik ke cache (tampilan langsung), rata-ratanya satu baris `server_metrics` per menit, disimpan 30 hari.
// Tanpa /proc (staging shared hosting, Windows lokal) langsung selesai tanpa mencatat.
Artisan::command('server:metrics {--samples=11} {--interval=5}', function (ServerMetrics $metrics) {
    if (! $metrics->collect((int) $this->option('samples'), (int) $this->option('interval'))) {
        $this->warn('/proc tidak terbaca di server ini; pemakaian server tidak dicatat.');

        return 0;
    }
    $this->info('Pemakaian server tercatat.');

    return 0;
})->purpose('Record server CPU, memory, disk and load from /proc for the System and Server page (30 days)');

Schedule::command('server:metrics')->everyMinute()->withoutOverlapping(2)->runInBackground();

Artisan::command('admin:create-super-admin {email} {name} {--role=super-admin : super-admin atau owner}', function (string $email, string $name) {
    $role = (string) $this->option('role');
    $password = $this->secret('Password (minimal 12 karakter, huruf besar, huruf kecil, angka)');

    $validator = Validator::make(compact('email', 'name', 'password', 'role'), [
        'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        'name' => ['required', 'string', 'max:255'],
        'password' => ['required', 'string', StaffPassword::rule()],
        'role' => ['required', 'in:super-admin,owner'],
    ]);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $error) {
            $this->error($error);
        }

        return 1;
    }

    DB::transaction(function () use ($email, $name, $password, $role) {
        $user = User::create(compact('email', 'name', 'password'));
        $user->assignRole($role);

        AuditLog::create([
            'action' => 'user.created',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'changes' => ['role' => $role, 'source' => 'artisan'],
        ]);
    });

    $this->info("Akun {$role} dibuat. MFA wajib didaftarkan saat login pertama.");

    return 0;
})->purpose('Create a Super Admin (default) or Owner account with --role=owner (run db:seed first)');

Artisan::command('admin:reset-mfa {email}', function (string $email, MfaService $mfa) {
    $user = User::where('email', $email)->first();

    if (! $user) {
        $this->error('Akun tidak ditemukan.');

        return 1;
    }

    if (! $this->confirm("Hapus MFA {$user->email}? Login berikutnya wajib mendaftar ulang.")) {
        return 1;
    }

    $mfa->reset($user, null);
    $this->info('MFA dihapus.');

    return 0;
})->purpose('Reset MFA for a user who lost their device and recovery codes');
