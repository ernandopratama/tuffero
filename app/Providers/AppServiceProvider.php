<?php

namespace App\Providers;

use App\Http\Middleware\EnsureSiteUnlocked;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\PromoContent;
use App\Models\Refund;
use App\Models\User;
use App\Models\Voucher;
use App\Models\Warehouse;
use App\Services\Chat\ChatModel;
use App\Services\Chat\ClaudeChatModel;
use App\Services\Marketing\ClaudeMarketingModel;
use App\Services\Marketing\MarketingModel;
use App\Services\Otp\LogOtpSender;
use App\Services\Otp\MetaWhatsAppOtpSender;
use App\Services\Otp\OtpSender;
use App\Services\Otp\UnavailableOtpSender;
use App\Services\Shipping\BiteshipShippingProvider;
use App\Services\Shipping\ShippingProvider;
use App\Services\Shipping\TestShippingProvider;
use App\Services\Shipping\UnavailableShippingProvider;
use App\Services\StudioAccess;
use App\Services\Translation\ClaudeTranslator;
use App\Services\Translation\Translator;
use App\Support\SessionLimits;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Satu instance per permintaan: bagikan Studio Video yang diterima dibaca sekali (D-183).
        $this->app->scoped(StudioAccess::class);
        $this->app->bind(ShippingProvider::class, fn () => match (true) {
            $this->app->environment('testing') => new TestShippingProvider,
            filled(config('services.biteship.key')) && filled(Warehouse::originPostalCode()) => new BiteshipShippingProvider,
            $this->app->environment('local') => new TestShippingProvider,
            default => new UnavailableShippingProvider,
        });
        $this->app->bind(OtpSender::class, fn () => match (true) {
            $this->app->environment('testing') => new LogOtpSender,
            MetaWhatsAppOtpSender::configured() => new MetaWhatsAppOtpSender,
            $this->app->environment('local') => new LogOtpSender,
            default => new UnavailableOtpSender,
        });
        $this->app->bind(Translator::class, ClaudeTranslator::class);
        $this->app->bind(ChatModel::class, ClaudeChatModel::class);
        $this->app->bind(MarketingModel::class, ClaudeMarketingModel::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Email pelanggan baru berstatus `sent` saat server email menerimanya (di worker), bukan saat masuk antrean.
        Event::listen(MessageSent::class, function (MessageSent $event) {
            if ($id = $event->data['notificationId'] ?? null) {
                CustomerNotification::whereKey($id)->update(['status' => CustomerNotification::SENT, 'error' => null]);
            }
        });

        // D-205: batas login role dibekukan ke sesi saat masuk, jadi perubahan batas baru berlaku di login berikutnya.
        Event::listen(Login::class, function (Login $event) {
            if ($event->guard !== 'web' || ! $event->user instanceof User || ! request()->hasSession()) {
                return;
            }
            $session = request()->session();
            $session->put(SessionLimits::SEEN, now()->getTimestamp());
            $limits = SessionLimits::forUser($event->user);
            $session->put(SessionLimits::KEY, $limits
                ? [...$limits, 'login_at' => now()->getTimestamp(), 'staff' => true]
                : ['idle' => (int) config('session.customer_idle_minutes', 120), 'max' => null, 'login_at' => now()->getTimestamp(), 'staff' => false]);
        });

        // Proxy (mis. Cloudflare) yang boleh menentukan IP pengunjung lewat X-Forwarded-For. Kosong berarti tidak ada yang dipercaya,
        // jadi header itu diabaikan. Dibaca dari config (bukan env di bootstrap) supaya tetap bekerja setelah config:cache.
        if ($proxies = config('app.trusted_proxies')) {
            TrustProxies::at($proxies);
        }

        // Production hanya HTTPS: url(), route(), canonical, sitemap, dan tautan email/WhatsApp dari antrean tidak boleh
        // menjadi http:// walau permintaan sampai ke PHP lewat proxy tanpa header skema.
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // CommentController dipakai dua jenis target, jadi parameternya tidak diberi tipe.
        Route::model('voucher', Voucher::class);
        Route::model('content', PromoContent::class);
        Route::model('order', Order::class);
        // Rincian refund di dashboard memakai nomor refund di alamatnya; API lama tetap memakai public_ref. Izin tetap diperiksa per rute.
        Route::bind('refund', fn (string $value) => Refund::where(preg_match('/^RF\d{4}-\d{6}$/', $value) ? 'refund_number' : 'public_ref', $value)->firstOrFail());
        Route::model('cancellation', OrderCancellationRequest::class);

        // Role dan izin memakai model bawaan Spatie (bukan HasPublicId), jadi ID publik diisi di sini dan rute
        // {role}/{permission} mencarinya lewat public_id (D-143). ID angka tidak diterima.
        foreach ([Role::class, Permission::class] as $model) {
            $model::creating(function ($row) {
                // Migrasi lama membuat izin sebelum kolom public_id ada; "sudah ada" diingat, "belum" dicek ulang.
                static $ready = [];
                $table = $row->getTable();
                if (! ($ready[$table] ?? false)) {
                    if (! Schema::hasColumn($table, 'public_id')) {
                        return;
                    }
                    $ready[$table] = true;
                }
                if (! $row->getAttribute('public_id')) {
                    $row->setAttribute('public_id', strtolower((string) Str::ulid()));
                }
            });
        }
        Route::bind('role', fn (string $value) => Role::where('public_id', $value)->firstOrFail());
        Route::bind('permission', fn (string $value) => Permission::where('public_id', $value)->firstOrFail());

        RateLimiter::for('login', function (Request $request) {
            $login = $request->input('login', $request->input('email'));

            return [
                Limit::perMinute(5)->by(Str::lower(is_string($login) ? trim($login) : '').'|'.$request->ip()),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Pengajuan batal pesanan dibayar: per akun (atau IP untuk tamu) dan per pesanan, supaya menebak kontak tetap terbatas.
        RateLimiter::for('order-cancellation', fn (Request $request) => [
            Limit::perMinutes(10, 5)->by('cancel|'.($request->user()->id ?? $request->ip())),
            Limit::perMinutes(10, 5)->by('cancel-ref|'.$request->route('ref')),
        ]);

        // Nomor pesanan dikunci sendiri supaya menebak email atau HP dari banyak IP tetap terbatas.
        RateLimiter::for('order-lookup', function (Request $request) {
            $number = $request->input('order_number');

            $key = is_string($number) ? Str::upper($number) : '';

            return [
                // Hanya percobaan gagal: pemilik yang datanya cocok boleh membuka form retur berkali-kali (D-243).
                Limit::perMinutes(15, 5)->by("pair|{$key}|".$request->ip())->after(fn (Response $response) => ! $response->isSuccessful()),
                Limit::perMinutes(15, 20)->by("number|{$key}"),
                Limit::perMinute(10)->by('ip|'.$request->ip()),
            ];
        });

        // Perkiraan refund dimuat tiap pilihan barang berubah (D-280), jadi yang berhasil lebih longgar; tebakan gagal dibatasi seperti Cek Pesanan.
        RateLimiter::for('refund-estimate', function (Request $request) {
            $number = $request->input('order_number');
            $key = is_string($number) ? Str::upper($number) : '';
            $failed = fn (Response $response) => ! $response->isSuccessful();

            return [
                Limit::perMinutes(15, 5)->by("pair|{$key}|".$request->ip())->after($failed),
                Limit::perMinutes(15, 20)->by("number|{$key}")->after($failed),
                Limit::perMinute(60)->by('ip|'.$request->ip()),
            ];
        });

        // Ongkir di chat memanggil penyedia tarif (Biteship kelak), jadi dibatasi per IP.
        // Cek ongkir checkout: 10 per menit per IP dan per sesi (D-075).
        RateLimiter::for('shipping-rates', fn (Request $request) => [
            Limit::perMinute(10)->by('shipping-rates|'.$request->ip()),
            Limit::perMinute(10)->by('shipping-rates-session|'.$request->session()->getId()),
        ]);

        // Cek ongkir di chat terbuka untuk siapa saja dan tiap cek memotong saldo Biteship: 5 per jam per IP (D-076).
        RateLimiter::for('chat-rates', fn (Request $request) => Limit::perHour(5)->by('chat-rates|'.$request->ip()));
        // Jawaban AI di chat memakai kunci Claude berbayar (D-061, D-081): batas per IP per menit dan per hari,
        // ditambah batas harian seluruh toko sebagai rem biaya. Batas belanja bulanan tetap diatur di Claude Console.
        RateLimiter::for('chat-ai', fn (Request $request) => [
            Limit::perMinute(6)->by('chat-ai-minute|'.$request->ip()),
            Limit::perDay(60)->by('chat-ai-day|'.$request->ip()),
            Limit::perDay(3000)->by('chat-ai-store'),
        ]);

        // Chat CS (D-283). Dibaca tiap 3 detik saat jendela terbuka: dibatasi per sesi, karena banyak pelanggan bisa berbagi satu IP seluler.
        RateLimiter::for('support-chat-poll', fn (Request $request) => [
            Limit::perMinute(60)->by('support-chat-poll|'.$request->session()->getId()),
            Limit::perMinute(600)->by('support-chat-poll-ip|'.$request->ip()),
        ]);
        RateLimiter::for('support-chat-start', fn (Request $request) => [
            Limit::perMinute(5)->by('support-chat-start|'.$request->ip()),
            Limit::perDay(30)->by('support-chat-start-day|'.$request->ip()),
        ]);
        RateLimiter::for('support-chat-send', fn (Request $request) => [
            Limit::perMinute(15)->by('support-chat-send|'.$request->ip()),
            Limit::perDay(300)->by('support-chat-send-day|'.$request->ip()),
        ]);

        // Pembuat draf konten AI memakai kunci Claude berbayar dan pencarian web (D-079): 5 per menit dan 20 per jam per akun staf.
        // Batas harian seluruh toko ada di MarketingGenerator::DAILY_LIMIT.
        RateLimiter::for('marketing-ai', fn (Request $request) => [
            Limit::perMinute(5)->by('marketing-ai-minute|'.$request->user()?->id),
            Limit::perHour(20)->by('marketing-ai-hour|'.$request->user()?->id),
        ]);

        // Penerima laporan Hermes (D-079): jadwal mingguan hanya butuh beberapa kiriman, jadi batasnya kecil per IP.
        RateLimiter::for('hermes-ingest', fn (Request $request) => [
            Limit::perMinute(10)->by('hermes-ingest-minute|'.$request->ip()),
            Limit::perDay(100)->by('hermes-ingest-day'),
        ]);

        // Hermes membaca metrik konten (D-150): rekap mingguan saja, jadi batasnya kecil.
        RateLimiter::for('hermes-read', fn (Request $request) => [
            Limit::perMinute(6)->by('hermes-read-minute|'.$request->ip()),
            Limit::perDay(50)->by('hermes-read-day'),
        ]);

        // Editor video (D-163): satu draf = 1 storyboard + sampai 12 foto, jadi sedikit lebih longgar dari Hermes.
        RateLimiter::for('video-editor', fn (Request $request) => [
            Limit::perMinute(30)->by('video-editor-minute|'.$request->ip()),
            Limit::perDay(500)->by('video-editor-day'),
        ]);

        // Pekerja video (D-166): memeriksa antrean tiap menit dan melapor progres beberapa kali per menit selama render.
        RateLimiter::for('video-worker', fn (Request $request) => [
            Limit::perMinute(60)->by('video-worker-minute|'.$request->ip()),
            Limit::perDay(5000)->by('video-worker-day'),
        ]);

        // Link preview Studio Video (5 Des 2026): halaman dan video (pemutar meminta potongan berkas berkali-kali) per IP, komentar
        // lebih ketat. Kuota 5 komentar per link tetap dijaga di StudioVideoLinkService.
        RateLimiter::for('studio-preview', fn (Request $request) => Limit::perMinute(120)->by('studio-preview|'.$request->ip()));
        RateLimiter::for('studio-preview-comment', fn (Request $request) => [
            Limit::perMinute(10)->by('studio-preview-comment-minute|'.$request->ip()),
            Limit::perHour(30)->by('studio-preview-comment-hour|'.$request->ip()),
        ]);

        // Batas kasar per permintaan. Batas pengiriman yang berbiaya (per nomor dan IP, D-093) ada di PhoneOtpService.
        // Password situs (D-162): per IP, plus batas gabungan supaya tebakan dari banyak IP ikut tertahan.
        RateLimiter::for('site-lock', function (Request $request) {
            $blocked = function (Request $request, array $headers) {
                EnsureSiteUnlocked::applyLocale($request);

                return response()->view('lock.index', ['next' => '/', 'error' => __('lock.throttled', ['seconds' => $headers['Retry-After'] ?? 60])], 429, $headers);
            };

            return [
                Limit::perMinute(5)->by('site-lock|'.$request->ip())->response($blocked),
                Limit::perHour(30)->by('site-lock-hour|'.$request->ip())->response($blocked),
                Limit::perMinute(60)->by('site-lock-all')->response($blocked),
            ];
        });
        RateLimiter::for('phone-otp', fn (Request $request) => Limit::perMinute(20)->by('phone-otp|'.$request->ip()));

        // Ubah profil dan password butuh password saat ini; dibatasi per akun supaya sesi yang dibajak tidak bisa menebaknya.
        RateLimiter::for('profile', fn (Request $request) => Limit::perMinute(5)->by('profile|'.($request->user()?->id ?: $request->ip())));

        // Dikunci per akun, bukan per IP, supaya menebak kode dari banyak IP tetap terbatas.
        RateLimiter::for('mfa', function (Request $request) {
            $key = $request->session()->get('mfa.pending_user_id') ?: $request->ip();

            return [
                Limit::perMinute(5)->by('minute|'.$key),
                Limit::perHour(30)->by('hour|'.$key),
            ];
        });
    }
}
