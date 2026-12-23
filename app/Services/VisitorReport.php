<?php

namespace App\Services;

use App\Models\CartSnapshot;
use App\Models\IpBlock;
use App\Models\ProductVariant;
use App\Models\SiteVisit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rekap dan laporan statistik pengunjung (D-184). Kunjungan mentah (90 hari) dirangkum per hari WIB ke `site_visit_daily`, yang
 * disimpan selamanya. Hari ini selalu dihitung langsung dari data mentah. Pengunjung dihitung unik per hari, jadi jumlah satu
 * rentang adalah jumlah pengunjung harian.
 */
class VisitorReport
{
    public const TZ = VisitorTracker::TZ;

    /** Langkah corong: kunci metrik => label. */
    public const FUNNEL = [
        'visitors' => 'Pengunjung',
        'f_product' => 'Lihat produk',
        'f_cart' => 'Tambah ke keranjang',
        'f_checkout' => 'Buka checkout',
        'f_order' => 'Pesanan dibuat',
        'f_paid' => 'Pesanan dibayar',
    ];

    private const TOP = 50;

    private ?CarbonImmutable $since = null;

    /**
     * Rangkuman satu hari WIB dari data mentah.
     *
     * @return list<array{metric: string, dim: string, value: int}>
     */
    public function summarize(string $date): array
    {
        $rows = [];
        $add = function (string $metric, iterable $pairs) use (&$rows) {
            foreach ($pairs as $dim => $value) {
                if ($value > 0) {
                    $rows[] = ['metric' => $metric, 'dim' => mb_substr((string) $dim, 0, 191), 'value' => (int) $value];
                }
            }
        };

        $pages = fn () => $this->day($date)->where('type', 'page')->where('status', 200);
        $distinct = fn (Builder $query) => (int) $query->distinct()->count('visitor');

        $add('visitors', ['' => $distinct($pages())]);
        $add('pageviews', ['' => $pages()->count()]);
        $add('kind', $this->grouped($pages(), 'kind'));
        $add('page', $this->grouped($pages(), 'path', self::TOP));
        $add('product', $this->grouped($pages()->where('kind', 'product')->whereNotNull('ref'), 'ref', self::TOP));
        $add('source', $this->grouped($pages()->where('source', '!=', 'internal'), 'source'));
        $add('device', $this->grouped($pages(), 'device', null, true));
        $add('not_found', $this->grouped($this->day($date)->where('type', 'page')->where('status', 404), 'path', self::TOP));

        $add('f_product', ['' => $distinct($pages()->where('kind', 'product'))]);
        $add('f_cart', ['' => $distinct($this->day($date)->where('type', 'cart_add'))]);
        $add('f_checkout', ['' => $distinct($pages()->where('kind', 'checkout'))]);
        $add('f_order', ['' => $distinct($this->day($date)->where('type', 'order'))]);
        $add('f_paid', ['' => $distinct($this->day($date)->where('type', 'order')->whereHas('order', fn ($q) => $q->whereNotNull('paid_at')))]);
        // Menambah ke keranjang tetapi tidak membuat pesanan di hari yang sama.
        $add('abandoned', ['' => $distinct($this->day($date)->where('type', 'cart_add')
            ->whereNotIn('visitor', $this->day($date)->where('type', 'order')->select('visitor')))]);

        return $rows;
    }

    /** Simpan rangkuman satu hari. Bisa diulang; hitungan bot (ditulis langsung saat terjadi) tidak disentuh. */
    public function rollup(string $date): int
    {
        $rows = array_map(fn (array $row) => ['date' => $date, ...$row], $this->summarize($date));

        DB::transaction(function () use ($date, $rows) {
            DB::table('site_visit_daily')->where('date', $date)->where('metric', '!=', 'bot')->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('site_visit_daily')->insert($chunk);
            }
        });

        return count($rows);
    }

    /**
     * Laporan halaman Pengunjung.
     *
     * @return array<string, mixed>
     */
    public function report(string $from, string $to, bool $fullIp): array
    {
        $rows = $this->rows($from, $to);
        $days = $this->dates($from, $to);
        $span = count($days);
        $prevTo = CarbonImmutable::parse($from)->subDay()->toDateString();
        $prev = $this->rows(CarbonImmutable::parse($from)->subDays($span)->toDateString(), $prevTo);

        $sum = fn (Collection $set, string $metric) => (int) $set->where('metric', $metric)->sum('value');
        $daily = fn (string $metric) => array_map(fn (string $d) => (int) $rows->where('date', $d)->where('metric', $metric)->sum('value'), $days);

        return [
            'range' => ['from' => $from, 'to' => $to],
            'kpis' => [
                'visitors' => $sum($rows, 'visitors'),
                'visitors_prev' => $sum($prev, 'visitors'),
                'pageviews' => $sum($rows, 'pageviews'),
                'online' => $this->online(),
                'not_found' => $sum($rows, 'not_found'),
                'abandoned' => $sum($rows, 'abandoned'),
            ],
            'chart' => [
                'title' => 'Pengunjung dan halaman dibuka per hari',
                'format' => 'number',
                'labels' => array_map(fn (string $d) => CarbonImmutable::parse($d)->locale('id')->translatedFormat('j M Y'), $days),
                'axis_labels' => array_map(fn (string $d) => CarbonImmutable::parse($d)->locale('id')->translatedFormat('j M'), $days),
                'series' => [
                    ['key' => 'visitors', 'name' => 'Pengunjung', 'tone' => 'primary', 'values' => $daily('visitors')],
                    ['key' => 'pageviews', 'name' => 'Halaman dibuka', 'tone' => 'accent', 'values' => $daily('pageviews')],
                ],
            ],
            'pages' => $this->top($rows, 'page', 10),
            'products' => $this->productNames($this->top($rows, 'product', 10)),
            'sources' => $this->top($rows, 'source', 12),
            'devices' => $this->top($rows, 'device', 3),
            'kinds' => $this->top($rows, 'kind', 12),
            'funnel' => array_map(fn (string $key, string $label) => ['key' => $key, 'label' => $label, 'value' => $sum($rows, $key)], array_keys(self::FUNNEL), self::FUNNEL),
            'not_found' => $this->top($rows, 'not_found', 30),
            'bots' => $this->top($rows, 'bot', 10),
            'rate_limits' => $this->rateLimits($from, $to, $fullIp),
            'ip_masked' => ! $fullIp,
            'carts' => $this->abandonedCarts(),
        ];
    }

    /**
     * Ringkasan untuk email mingguan: Senin sampai Minggu WIB yang baru lewat, dibanding minggu sebelumnya.
     *
     * @return array<string, mixed>
     */
    public function weekly(CarbonImmutable $monday): array
    {
        $from = $monday->toDateString();
        $to = $monday->addDays(6)->toDateString();
        $report = $this->report($from, $to, false);

        return [
            'from' => $from,
            'to' => $to,
            'kpis' => $report['kpis'],
            'funnel' => $report['funnel'],
            'pages' => array_slice($report['pages'], 0, 5),
            'sources' => array_slice($report['sources'], 0, 5),
            'carts' => $report['carts']['total'],
        ];
    }

    /** Awal hari WIB pertama yang punya data pengunjung (UTC); sebelum itu tidak dicatat. Null bila belum ada data sama sekali. */
    public function since(): ?CarbonImmutable
    {
        if ($this->since) {
            return $this->since;
        }

        $day = DB::table('site_visit_daily')->where('metric', 'visitors')->min('date');
        $raw = $day === null ? SiteVisit::min('created_at') : null;

        return $this->since = match (true) {
            $day !== null => CarbonImmutable::parse(substr((string) $day, 0, 10), self::TZ)->utc(),
            $raw !== null => CarbonImmutable::parse($raw, 'UTC')->setTimezone(self::TZ)->startOfDay()->utc(),
            default => null,
        };
    }

    /**
     * Pengunjung unik per tanggal WIB untuk halaman Laporan. Null = tidak dicatat (sebelum pencatatan dimulai) atau belum terjadi.
     *
     * @return array<string, int|null>
     */
    public function dailyVisitors(string $from, string $to): array
    {
        $today = now(self::TZ)->toDateString();
        $since = $this->since()?->setTimezone(self::TZ)->toDateString();
        $stored = DB::table('site_visit_daily')->where('metric', 'visitors')->whereBetween('date', [$from, $to])->get(['date', 'value'])
            ->mapWithKeys(fn ($r) => [substr((string) $r->date, 0, 10) => (int) $r->value]);
        $out = [];
        foreach ($this->dates($from, $to) as $date) {
            $out[$date] = match (true) {
                $since === null || $date < $since || $date > $today => null,
                $date === $today => $this->pageVisitors($this->day($date)),
                default => $stored[$date] ?? 0,
            };
        }

        return $out;
    }

    /** Pengunjung unik di potongan hari, dari kunjungan mentah. Null bila tidak dicatat atau data mentahnya sudah dihapus. */
    public function visitorsBetween(CarbonImmutable $start, CarbonImmutable $end): ?int
    {
        $since = $this->since();
        if ($since === null || $start->lt($since) || $start->lt(now()->subDays(SiteVisit::KEEP_DAYS))) {
            return null;
        }

        return $this->pageVisitors(SiteVisit::query()->whereBetween('created_at', [$start, $end]));
    }

    /** @param  Builder<SiteVisit>  $query */
    private function pageVisitors(Builder $query): int
    {
        return (int) $query->where('type', 'page')->where('status', 200)->distinct()->count('visitor');
    }

    /** @return Collection<int, object{date: string, metric: string, dim: string, value: int}&\stdClass> */
    private function rows(string $from, string $to): Collection
    {
        $today = now(self::TZ)->toDateString();
        $stored = DB::table('site_visit_daily')->whereBetween('date', [$from, $to])
            ->get()->map(fn ($r) => (object) ['date' => substr((string) $r->date, 0, 10), 'metric' => (string) $r->metric, 'dim' => (string) $r->dim, 'value' => (int) $r->value]);

        if ($from > $today || $to < $today) {
            return $stored;
        }

        // Hari ini belum direkap: dihitung langsung (hitungan bot hari ini sudah ada di tabel rekap).
        return $stored->reject(fn ($r) => $r->date === $today && $r->metric !== 'bot')
            ->concat(array_map(fn (array $r) => (object) ['date' => $today, ...$r], $this->summarize($today)));
    }

    /** @return list<array{label: string, value: int}> */
    private function top(Collection $rows, string $metric, int $limit): array
    {
        return $rows->where('metric', $metric)->groupBy('dim')
            ->map(fn (Collection $group, $dim) => ['label' => (string) $dim, 'value' => (int) $group->sum('value')])
            ->sortByDesc('value')->take($limit)->values()->all();
    }

    /**
     * @param  list<array{label: string, value: int}>  $rows
     * @return list<array{label: string, sku: string, value: int}>
     */
    private function productNames(array $rows): array
    {
        $skus = array_column($rows, 'label');
        $names = $skus === [] ? collect() : ProductVariant::with('product:id,name')
            ->whereIn(DB::raw('lower(sku)'), $skus)->get()
            ->mapWithKeys(fn (ProductVariant $v) => [strtolower($v->sku) => $v->product?->name]);

        return array_map(fn (array $row) => ['label' => $names[$row['label']] ?? $row['label'], 'sku' => $row['label'], 'value' => $row['value']], $rows);
    }

    private function online(): int
    {
        return (int) SiteVisit::where('type', 'page')->where('created_at', '>=', now()->subMinutes(5))->distinct()->count('visitor');
    }

    /** @return list<array{limiter: string, ip: string, hits: int, last_at: ?string}> */
    private function rateLimits(string $from, string $to, bool $fullIp): array
    {
        return DB::table('rate_limit_hits')->whereBetween('date', [$from, $to])
            ->selectRaw('limiter, ip, sum(hits) as hits, max(last_at) as last_at')
            ->groupBy('limiter', 'ip')->orderByDesc('hits')->limit(50)->get()
            ->map(fn ($r) => [
                'limiter' => $r->limiter,
                'ip' => $fullIp ? $r->ip : self::maskIp($r->ip),
                // D-185: hanya Super Admin yang melihat status blokir (dan IP lengkap untuk memblokir).
                'blocked' => $fullIp && IpBlock::blocks($r->ip),
                'hits' => (int) $r->hits,
                'last_at' => $r->last_at ? CarbonImmutable::parse($r->last_at, 'UTC')->toIso8601String() : null,
            ])->all();
    }

    /** @return array{total: int, rows: list<array<string, mixed>>} */
    private function abandonedCarts(): array
    {
        $idle = CartSnapshot::where('updated_at', '<', now()->subMinutes(CartSnapshot::IDLE_MINUTES))->where('item_count', '>', 0);

        return [
            'total' => (clone $idle)->count(),
            'rows' => $idle->with('user:id,name,email,public_id')->latest('updated_at')->limit(50)->get()
                ->map(fn (CartSnapshot $cart) => [
                    'id' => $cart->id,
                    'customer' => $cart->user?->name,
                    'email' => $cart->user?->email,
                    'customer_id' => $cart->user?->public_id,
                    'items' => $cart->items,
                    'item_count' => $cart->item_count,
                    'value' => (int) $cart->value,
                    'updated_at' => $cart->updated_at?->toIso8601String(),
                ])->all(),
        ];
    }

    public static function maskIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return implode('.', array_slice(explode('.', $ip), 0, 2)).'.x.x';
        }

        return implode(':', array_slice(explode(':', $ip), 0, 2)).':…';
    }

    /** @return Builder<SiteVisit> */
    private function day(string $date): Builder
    {
        $start = CarbonImmutable::parse($date, self::TZ)->startOfDay()->utc();

        return SiteVisit::query()->where('created_at', '>=', $start)->where('created_at', '<', $start->addDay());
    }

    /**
     * @param  Builder<SiteVisit>  $query
     * @return array<string, int>
     */
    private function grouped(Builder $query, string $column, ?int $limit = null, bool $distinct = false): array
    {
        $query = $query->whereNotNull($column)
            ->selectRaw($column.' as dim, '.($distinct ? 'count(distinct visitor)' : 'count(*)').' as total')
            ->groupBy($column)->orderByDesc('total');

        return $query->when($limit, fn ($q) => $q->limit($limit))->pluck('total', 'dim')->map(fn ($v) => (int) $v)->all();
    }

    /** @return list<string> */
    private function dates(string $from, string $to): array
    {
        $dates = [];
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        return $dates;
    }
}
