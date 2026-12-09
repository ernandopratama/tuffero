<?php

namespace App\Services;

use App\Models\CartSnapshot;
use App\Models\SiteVisit;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pencatat pengunjung toko tanpa cookie (D-184). Tidak menyimpan IP: pengunjung dikenali dari hash IP + browser + garam acak yang
 * berganti setiap hari (WIB), jadi pengunjung yang sama hanya terhitung sekali per hari dan tidak bisa dilacak antarhari.
 * Staf yang sedang masuk, bot, dan prefetch tidak dihitung. Galat di sini tidak boleh mengganggu toko, jadi pemanggil menangkapnya.
 */
class VisitorTracker
{
    public const TZ = 'Asia/Jakarta';

    private const BOT = '/bot|crawl|spider|slurp|facebookexternalhit|embedly|preview|monitor|uptime|curl|wget|python|headless|lighthouse|httpclient|okhttp|java\/|go-http|scan|axios|node-fetch|postman/i';

    /** Halaman toko (pola rute) => jenis halaman. */
    private const KINDS = [
        '/' => 'home',
        'produk' => 'catalog',
        'produk/{sku}' => 'product',
        'kategori/{slug}' => 'category',
        'voucher' => 'promo',
        'promo' => 'promo',
        'promo/{slug}' => 'promo',
        'keranjang' => 'cart',
        'checkout' => 'checkout',
        'pesanan/{ref}' => 'order',
        'cek-pesanan' => 'service',
        'ajukan-refund' => 'service',
        'masuk' => 'auth',
        'daftar' => 'auth',
    ];

    /** Potongan nama situs asal => sumber. Urutan penting: `t.co` dicek setelah yang lain. */
    private const SOURCES = [
        'google' => 'google', 'bing' => 'bing', 'instagram' => 'instagram', 'facebook' => 'facebook', 'fb.' => 'facebook',
        'messenger' => 'facebook', 'tiktok' => 'tiktok', 'whatsapp' => 'whatsapp', 'wa.me' => 'whatsapp', 'youtube' => 'youtube',
        'youtu.be' => 'youtube', 'twitter' => 'x', 'x.com' => 'x', 't.co' => 'x',
    ];

    public function page(Request $request, Response $response): void
    {
        $status = $response->getStatusCode();

        if (! in_array($status, [200, 404], true) || ! $request->isMethod('GET') || $this->isPrefetch($request) || ! $this->trackable($request)) {
            return;
        }

        $uri = $request->route()?->uri();
        $kind = $status === 404 ? 'missing' : (self::KINDS[$uri] ?? (str_starts_with((string) $uri, 'akun') ? 'account' : 'info'));
        // Alamat pesanan memuat kode rahasia akses, jadi tidak disimpan. Query tidak pernah disimpan (bisa berisi token).
        $path = $kind === 'order' ? '/pesanan/*' : Str::limit('/'.ltrim($request->path(), '/'), 250, '');
        $utm = Str::lower(Str::limit((string) $request->query('utm_source'), 50, ''));
        $referrer = $this->referrerHost($request);
        $source = $this->source($utm, $referrer, $request->getHost());

        SiteVisit::create([
            ...$this->base($request, 'page'),
            'kind' => $kind,
            'path' => $path,
            'ref' => $kind === 'product' ? Str::limit(Str::lower((string) $request->route('sku')), 64, '') : null,
            'status' => $status,
            'source' => $source,
            'referrer_host' => $source === 'internal' ? null : $referrer,
            'utm_source' => $utm ?: null,
            'utm_campaign' => Str::limit((string) $request->query('utm_campaign'), 100, '') ?: null,
            'device' => $this->device((string) $request->userAgent()),
            'locale' => app()->getLocale() === 'en' ? 'en' : 'id',
        ]);
    }

    /** Peristiwa corong dari server: `cart_add` atau `order`. */
    public function event(Request $request, string $type, ?int $orderId = null): void
    {
        if (! $this->trackable($request)) {
            return;
        }

        SiteVisit::create([...$this->base($request, $type), 'order_id' => $orderId]);
    }

    /**
     * Keranjang pelanggan yang sedang masuk disalin supaya staf bisa melihat keranjang yang ditinggal. Tamu dan staf dilewati.
     *
     * @param  array{items: list<array<string, mixed>>}  $summary
     */
    public function snapshotCart(?User $user, array $summary): void
    {
        if (! $user || $user->getRoleNames()->isNotEmpty()) {
            return;
        }

        if ($summary['items'] === []) {
            CartSnapshot::where('user_id', $user->id)->delete();

            return;
        }

        CartSnapshot::updateOrCreate(['user_id' => $user->id], [
            'items' => array_map(fn (array $item) => [
                'sku' => $item['sku'],
                'name' => trim($item['product_name'].' '.$item['variant_name']),
                'quantity' => $item['quantity'],
                'price' => $item['price'],
            ], $summary['items']),
            'item_count' => array_sum(array_column($summary['items'], 'quantity')),
            'value' => array_sum(array_map(fn (array $item) => $item['price'] * $item['quantity'], $summary['items'])),
        ]);
    }

    /** Batas akses terlewati (429): IP asli dicatat 14 hari supaya penyalahguna bisa diblokir. Satu baris per hari, batas, dan IP. */
    public function rateLimited(Request $request): void
    {
        $route = $request->route();
        $throttle = collect($route?->gatherMiddleware() ?? [])->first(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'));
        $name = $throttle ? explode(',', substr($throttle, 9))[0] : '';
        // throttle:20,1 tidak bernama: alamatnya yang dipakai sebagai nama.
        self::limitHit($name === '' || is_numeric($name) ? '/'.ltrim((string) $route?->uri(), '/') : $name, (string) $request->ip());
    }

    /**
     * Batas buatan sendiri (kode WhatsApp, kode pendaftaran, chat) juga dicatat (D-185). Tidak pernah menggagalkan pemanggil.
     */
    public static function limitHit(string $limiter, string $ip): void
    {
        try {
            DB::table('rate_limit_hits')->upsert(
                [['date' => now(self::TZ)->toDateString(), 'limiter' => Str::limit($limiter, 60, ''), 'ip' => Str::limit($ip, 45, ''), 'hits' => 1, 'last_at' => now()]],
                ['date', 'limiter', 'ip'],
                ['hits' => DB::raw('hits + 1'), 'last_at'],
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function isBot(string $userAgent): bool
    {
        return $userAgent === '' || preg_match(self::BOT, $userAgent) === 1;
    }

    private function trackable(Request $request): bool
    {
        $agent = (string) $request->userAgent();

        if ($this->isBot($agent)) {
            $this->increment('site_visit_daily', ['date' => now(self::TZ)->toDateString(), 'metric' => 'bot', 'dim' => $this->botName($agent)], 'value');

            return false;
        }

        // Staf yang membuka toko tidak dihitung. Sejak D-207 toko tidak melihat akun staf, jadi cookie dashboard yang menjadi penanda
        // (perangkat yang pernah membuka /login juga tidak dihitung).
        return ! $request->cookies->has((string) config('session.admin_cookie')) && ! $request->user()?->getRoleNames()->isNotEmpty();
    }

    /** @return array{visitor: string, user_id: int|null, type: string, created_at: Carbon} */
    private function base(Request $request, string $type): array
    {
        $day = now(self::TZ)->toDateString();
        // shortcut: garam hilang bila cache dikosongkan, pengunjung hari itu bisa terhitung dua kali; pindah ke tabel bila mengganggu.
        $salt = Cache::remember("visitors:salt:{$day}", now()->addDays(2), fn () => bin2hex(random_bytes(16)));

        return [
            'visitor' => substr(hash('sha256', $salt.'|'.$request->ip().'|'.$request->userAgent()), 0, 16),
            'user_id' => $request->user()?->id,
            'type' => $type,
            'created_at' => now(),
        ];
    }

    private function isPrefetch(Request $request): bool
    {
        return str_contains(strtolower($request->header('Sec-Purpose', '').$request->header('Purpose', '')), 'prefetch');
    }

    private function referrerHost(Request $request): ?string
    {
        $host = parse_url((string) $request->headers->get('referer'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? Str::limit(Str::lower(preg_replace('/^www\./', '', $host)), 100, '') : null;
    }

    private function source(string $utm, ?string $referrer, string $host): string
    {
        if ($utm === '' && $referrer === preg_replace('/^www\./', '', Str::lower($host))) {
            return 'internal';
        }

        $from = $utm ?: $referrer;

        if (! $from) {
            return 'direct';
        }

        foreach (self::SOURCES as $needle => $source) {
            if (str_contains($from, $needle)) {
                return $source;
            }
        }

        return 'other';
    }

    private function device(string $agent): string
    {
        return match (true) {
            (bool) preg_match('/ipad|tablet|android(?!.*mobile)/i', $agent) => 'tablet',
            (bool) preg_match('/mobi|iphone|android/i', $agent) => 'mobile',
            default => 'desktop',
        };
    }

    private function botName(string $agent): string
    {
        if ($agent === '') {
            return 'tanpa nama';
        }

        return preg_match('/([a-z0-9_.\-]*(?:bot|crawler|spider)[a-z0-9_.\-]*)/i', $agent, $m) ? Str::limit($m[1], 60, '') : 'lainnya';
    }

    /**
     * Tambah satu ke kolom penghitung; baris dibuat bila belum ada.
     *
     * @param  array<string, string>  $keys
     * @param  array<string, mixed>  $extra
     */
    private function increment(string $table, array $keys, string $column, array $extra = []): void
    {
        DB::table($table)->upsert([[...$keys, $column => 1, ...$extra]], array_keys($keys), [$column => DB::raw("{$column} + 1"), ...array_keys($extra)]);
    }
}
