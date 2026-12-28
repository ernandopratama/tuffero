<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\Order;
use App\Models\PromoContent;
use App\Models\Refund;
use App\Models\RefundItem;
use App\Models\RefundReturn;
use App\Models\User;
use App\Models\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Halaman Laporan. `reports.view_summary` (Marketing) menerima hitungan saja; rupiah dan data pesanan
 * hanya dikirim bila akun memegang `reports.view` (Pemilik, Super Admin). Data pelanggan tidak pernah dikirim.
 */
class ReportService
{
    private const REASONS = [
        'damaged' => 'Rusak', 'wrong_item' => 'Salah barang', 'missing_item' => 'Barang kurang',
        'not_fit_for_consumption' => 'Tidak layak konsumsi', 'return_unopened' => 'Retur produk utuh', 'other' => 'Lainnya',
    ];

    private const CHOICES = ['refund' => 'Dana kembali', 'resend' => 'Kirim ulang atau tukar', 'voucher' => 'Voucher'];

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    private const TZ = 'Asia/Jakarta';

    /** Pengelompokan periode => nama untuk judul ("per hari"). */
    public const GROUPS = ['day' => 'hari', 'week' => 'minggu', 'month' => 'bulan', 'year' => 'tahun'];

    /** Rentang terpanjang sekali tampil, hari (sama dengan ekspor penjualan finance); per hari lebih pendek supaya grafik terbaca. */
    public const MAX_DAYS = 366;

    public const MAX_DAYS_DAILY = 92;

    /**
     * Periode bawaan halaman Laporan: tanggal 1 bulan ini sampai hari ini (waktu Jakarta), per hari.
     *
     * @return array{from: string, to: string, group: string}
     */
    public static function defaultPeriod(?CarbonImmutable $now = null): array
    {
        $today = ($now ?? CarbonImmutable::now())->setTimezone(self::TZ);

        return ['from' => $today->startOfMonth()->toDateString(), 'to' => $today->toDateString(), 'group' => 'day'];
    }

    /**
     * @param  array{from: string, to: string, group: string}  $period  tanggal Jakarta (Y-m-d, kedua ujung termasuk), sudah divalidasi controller
     * @return array<string, mixed>
     */
    public function build(User $user, array $period, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $money = $user->can('reports.view');
        $buckets = $this->buckets($period);
        [$range, $previous] = $this->comparison($period, $now);

        return [
            'money' => $money,
            'generated_at' => $now->toIso8601String(),
            'period' => $period + ['name' => self::GROUPS[$period['group']]],
            'metrics' => $this->metrics($user, $period, $buckets, $range, $previous, $now),
            // Angka keuangan: hanya `reports.view` (tanpa izin baru). Marketing tidak menerimanya.
            'returns' => $money ? $this->returns($period, $buckets) : null,
            'cancellations' => $money ? $this->cancellations($period, $buckets) : null,
            'refund_detail' => $money ? $this->refundDetail($period, $buckets) : null,
            'top_products' => $this->topProducts($range, $previous, $money),
            'vouchers' => $this->vouchers($now),
            'campaigns' => $this->campaigns($now),
            'contents' => $this->contents(),
        ];
    }

    /**
     * Rentang periode dan pembandingnya: rentang sama panjang tepat sebelumnya. Periode yang masih berjalan dibandingkan sampai jam
     * yang sama (hari ini pukul 10 dengan kemarin sampai pukul 10), supaya hari yang belum selesai tidak selalu tampak turun.
     *
     * @param  array{from: string, to: string, group: string}  $period
     * @return array{0: array{0: CarbonImmutable, 1: CarbonImmutable}, 1: array{0: CarbonImmutable, 1: CarbonImmutable}}
     */
    private function comparison(array $period, CarbonImmutable $now): array
    {
        $start = CarbonImmutable::parse($period['from'], self::TZ)->startOfDay()->utc();
        $end = CarbonImmutable::parse($period['to'], self::TZ)->endOfDay()->utc();
        $days = $this->days($period);
        $end = $now->betweenIncluded($start, $end) ? $now->utc() : $end;

        return [[$start, $end], [$start->subDays($days), $end->subDays($days)]];
    }

    /** @param  array{from: string, to: string, group: string}  $period */
    private function days(array $period): int
    {
        return (int) CarbonImmutable::parse($period['from'])->diffInDays(CarbonImmutable::parse($period['to'])) + 1;
    }

    /**
     * Kartu "Metrik utama" (D-259): total, total pembanding, dan deret per potongan untuk tiap metrik. Periode satu hari ditampilkan per
     * jam. Potongan yang belum terjadi bernilai null, jadi garisnya berhenti di jam atau hari ini. Rupiah hanya untuk `reports.view`;
     * pengunjung hanya untuk `visitors.view`.
     *
     * @param  array{from: string, to: string, group: string}  $period
     * @param  list<array{label: string, short: string, range: array{0: CarbonImmutable, 1: CarbonImmutable}}>  $buckets
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $previous
     * @return array<string, mixed>
     */
    private function metrics(User $user, array $period, array $buckets, array $range, array $previous, CarbonImmutable $now): array
    {
        $money = $user->can('reports.view');
        $days = $this->days($period);
        $hourly = $days === 1;
        $buckets = $hourly ? $this->hours($period['from']) : $buckets;
        $before = array_map(fn (array $b) => [$b['range'][0]->subDays($days), $b['range'][1]->subDays($days)], $buckets);

        $visits = $user->can('visitors.view') ? app(VisitorReport::class) : null;
        $since = $visits?->since();
        $daily = $visits?->dailyVisitors($previous[0]->setTimezone(self::TZ)->toDateString(), $period['to']) ?? [];

        $measure = fn (array $r, bool $hour = false) => $this->measure($r, $money, $visits, $daily, $since, $hour);
        $total = $measure($range);
        $totalBefore = $measure($previous);
        // Pembanding yang sebagian harinya belum dicatat akan tampak terlalu kecil, jadi tidak ditampilkan.
        if ($since === null || $previous[0]->lt($since)) {
            $totalBefore['visitors'] = $totalBefore['conversion'] = null;
        }
        $values = array_map(fn (array $b) => $b['range'][0]->gt($now) ? null : $measure($b['range'], $hourly), $buckets);
        $valuesBefore = array_map(fn (array $r) => $measure($r, $hourly), $before);

        $defs = [
            ['revenue', 'Pendapatan kotor', 'rupiah', $money],
            ['units', 'Produk terjual', 'number', true],
            ['orders', 'Pesanan', 'number', true],
            ['average', 'Rata-rata per pesanan', 'rupiah', $money],
            ['visitors', 'Pengunjung website', 'number', $visits !== null],
            ['conversion', 'Tingkat pembelian', 'percent', $visits !== null],
            // Kotor, dana dikembalikan, dan bersih memakai definisi yang sama dengan ringkasan Pemilik (RevenueService).
            ['net', 'Pendapatan bersih', 'rupiah', $money],
            ['refunded', 'Dana dikembalikan', 'rupiah', $money],
            // D-126: potongan gratis ongkir yang ditanggung toko.
            ['shipping_subsidy', 'Subsidi ongkir', 'rupiah', $money],
        ];

        $local = fn (CarbonImmutable $d) => $d->setTimezone(self::TZ);

        return [
            'by' => $hourly ? 'jam' : self::GROUPS[$period['group']],
            'compare' => ['from' => $local($previous[0])->toDateString(), 'to' => $local($previous[1])->toDateString()],
            'visitors_since' => $since && $since->gt($range[0]) ? $local($since)->toDateString() : null,
            'labels' => array_column($buckets, 'label'),
            'axis_labels' => array_column($buckets, 'short'),
            // Potongan pembanding tidak selalu tepat satu minggu atau bulan kalender, jadi labelnya rentang tanggal.
            'previous_labels' => array_map(fn (array $r) => $hourly ? $this->hourLabel($local($r[0])) : $this->label($local($r[0]), $local($r[1]), 'week'), $before),
            'items' => array_map(fn (array $d) => [
                'key' => $d[0], 'name' => $d[1], 'format' => $d[2],
                'total' => $total[$d[0]], 'previous_total' => $totalBefore[$d[0]],
                'values' => array_map(fn (?array $v) => $v[$d[0]] ?? null, $values),
                'previous_values' => array_column($valuesBefore, $d[0]),
            ], array_values(array_filter($defs, fn (array $d) => $d[3]))),
        ];
    }

    /**
     * Semua metrik untuk satu rentang. Rata-rata dan tingkat pembelian null bila pembaginya nol atau tidak dicatat.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @param  array<string, int|null>  $daily  pengunjung per tanggal WIB
     * @return array<string, int|float|null>
     */
    private function measure(array $range, bool $money, ?VisitorReport $visits, array $daily, ?CarbonImmutable $since, bool $hour = false): array
    {
        $revenue = app(RevenueService::class);
        $orders = $revenue->paidCount($range);
        $gross = $money ? $revenue->gross($range) : 0;
        $refunded = $money ? $revenue->refunded($range) : 0;
        $visitors = $visits ? $this->visitors($range, $visits, $daily, $hour) : null;
        // Pesanan sebelum pencatatan pengunjung dimulai tidak ikut dibagi.
        $buyers = $visitors && $since && $since->gt($range[0]) ? $revenue->paidCount([$since, $range[1]]) : $orders;

        return [
            'orders' => $orders,
            'units' => (int) DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.payment_status', 'paid')->whereBetween('orders.paid_at', $range)->sum('order_items.quantity'),
            'revenue' => $gross,
            'refunded' => $refunded,
            'net' => $gross - $refunded,
            'average' => $orders > 0 ? (int) round($gross / $orders) : null,
            'shipping_subsidy' => $money ? $revenue->shippingSubsidy($range) : 0,
            'visitors' => $visitors,
            'conversion' => $visitors ? round($buyers / $visitors * 100, 2) : null,
        ];
    }

    /**
     * Pengunjung di satu rentang: hari penuh dari rekap harian, potongan hari (per jam, atau pembanding sampai jam yang sama) dari
     * kunjungan mentah. Potongan hari yang data mentahnya sudah dihapus (90 hari) memakai angka satu hari penuh, kecuali per jam.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @param  array<string, int|null>  $daily
     */
    private function visitors(array $range, VisitorReport $visits, array $daily, bool $hour): ?int
    {
        $start = $range[0]->setTimezone(self::TZ);
        $end = $range[1]->setTimezone(self::TZ);
        if ($hour) {
            return $visits->visitorsBetween($range[0], $range[1]);
        }

        $sum = null;
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $value = $daily[$date] ?? null;
            if ($value !== null && $date === $end->toDateString() && $end->lt($end->endOfDay()->startOfSecond())) {
                $value = $visits->visitorsBetween($day->utc(), $range[1]) ?? $value;
            }
            $sum = $value === null ? $sum : (int) $sum + $value;
        }

        return $sum;
    }

    /**
     * Potongan per jam untuk periode satu hari.
     *
     * @return list<array{label: string, short: string, range: array{0: CarbonImmutable, 1: CarbonImmutable}}>
     */
    private function hours(string $date): array
    {
        $day = CarbonImmutable::parse($date, self::TZ)->startOfDay();

        return array_map(function (int $h) use ($day) {
            $start = $day->addHours($h);

            return ['label' => $this->hourLabel($start), 'short' => $start->format('H.i'), 'range' => [$start->utc(), $start->endOfHour()->utc()]];
        }, range(0, 23));
    }

    private function hourLabel(CarbonImmutable $start): string
    {
        return $this->label($start, $start, 'day').', '.$start->format('H.i').'–'.$start->endOfHour()->format('H.i');
    }

    /**
     * Potongan periode (waktu Jakarta) dari terlama ke terbaru, dengan batas UTC untuk kueri (database menyimpan UTC; Laravel memformat
     * Carbon dengan zonanya sendiri). Potongan pertama dan terakhir dipangkas ke ujung periode; minggu dimulai Senin.
     * shortcut: tiap potongan dihitung dengan kueri sendiri lewat RevenueService (paling banyak 92 hari per hari ditambah pembandingnya, sekitar 1.200 kueri)
     * supaya rumusnya satu dengan ringkasan Pemilik; ganti ke GROUP BY bila halaman terasa lambat di produksi.
     *
     * @param  array{from: string, to: string, group: string}  $period
     * @return list<array{label: string, short: string, range: array{0: CarbonImmutable, 1: CarbonImmutable}}>
     */
    private function buckets(array $period): array
    {
        $from = CarbonImmutable::parse($period['from'], self::TZ)->startOfDay();
        $to = CarbonImmutable::parse($period['to'], self::TZ)->endOfDay();
        $years = $from->year !== $to->year;
        $out = [];

        for ($start = $from; $start <= $to; $start = $end->startOfDay()->addDay()) {
            $end = match ($period['group']) {
                'week' => $start->endOfWeek(CarbonImmutable::SUNDAY),
                'month' => $start->endOfMonth(),
                'year' => $start->endOfYear(),
                default => $start->endOfDay(),
            };
            $end = $end->min($to);
            $out[] = ['label' => $this->label($start, $end, $period['group']), 'short' => $this->short($start, $period['group'], $years), 'range' => [$start->setTimezone('UTC'), $end->setTimezone('UTC')]];
        }

        return $out;
    }

    private function label(CarbonImmutable $start, CarbonImmutable $end, string $group): string
    {
        $day = fn (CarbonImmutable $d, bool $year = true) => $d->day.' '.self::MONTHS[$d->month - 1].($year ? ' '.$d->year : '');

        if ($group === 'week' && ! $start->isSameDay($end)) {
            $first = $start->year !== $end->year ? $day($start) : ($start->month !== $end->month ? $day($start, false) : (string) $start->day);

            return $first.'–'.$day($end);
        }

        return match ($group) {
            'day', 'week' => $day($start),
            'month' => self::MONTHS[$start->month - 1].' '.$start->year,
            default => (string) $start->year,
        };
    }

    /** Label pendek sumbu grafik; label lengkap tetap di tooltip, tabel, dan berkas. */
    private function short(CarbonImmutable $start, string $group, bool $years): string
    {
        return match ($group) {
            'day', 'week' => $start->day.' '.self::MONTHS[$start->month - 1],
            'month' => self::MONTHS[$start->month - 1].($years ? ' '.$start->format('y') : ''),
            default => (string) $start->year,
        };
    }

    /**
     * Rekap retur per potongan periode, terbaru di atas (D-130). Pengajuan dihitung di periode diajukan; dana dikembalikan di periode
     * `refunded_at`, rumus yang sama dengan RevenueService. Retur = produk utuh (`return_unopened`); klaim = barang bermasalah dan alasan lain.
     * Juga dipakai ekspor xlsx (ReportController::export), jadi angka berkas sama dengan layar.
     *
     * @param  array{from: string, to: string, group: string}  $period
     * @param  list<array{label: string, short: string, range: array{0: CarbonImmutable, 1: CarbonImmutable}}>|null  $buckets
     * @return list<array<string, int|string>>
     */
    public function returns(array $period, ?array $buckets = null): array
    {
        $revenue = app(RevenueService::class);

        return array_map(function (array $m) use ($revenue) {
            $r = Refund::whereBetween('created_at', $m['range'])
                ->selectRaw('COUNT(*) AS submitted')
                ->selectRaw('COALESCE(SUM(CASE WHEN reason_type = ? THEN 1 ELSE 0 END), 0) AS returns', [Refund::RETURN_REASON])
                ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS rejected', [Refund::REJECTED])
                ->selectRaw('COALESCE(SUM(CASE WHEN customer_choice = ? THEN 1 ELSE 0 END), 0) AS resend', ['resend'])
                ->selectRaw('COALESCE(SUM(CASE WHEN customer_choice = ? THEN 1 ELSE 0 END), 0) AS voucher', ['voucher'])
                ->toBase()->first();
            $paid = $revenue->claimRefunds($m['range']);

            return [
                'label' => $m['label'], 'submitted' => (int) $r->submitted, 'returns' => (int) $r->returns, 'claims' => (int) $r->submitted - (int) $r->returns,
                'rejected' => (int) $r->rejected, 'resend' => (int) $r->resend, 'voucher' => (int) $r->voucher,
                'refunded_count' => $paid['return_count'] + $paid['claim_count'], 'refunded_return' => $paid['return'], 'refunded_claim' => $paid['claim'], 'refunded_total' => $paid['return'] + $paid['claim'],
            ];
        }, array_reverse($buckets ?? $this->buckets($period)));
    }

    /**
     * Rincian refund dan retur seluruh periode tampil (D-279). Hitungan status, alasan, penyelesaian, produk, dan rasio memakai tanggal
     * diajukan (status saat ini); dana, kirim ulang, voucher, dan lama proses memakai `refunded_at`, sama dengan rekap retur; ongkir
     * kirim balik memakai tanggal resi terbit. Hanya angka dan nama produk, tanpa data pelanggan.
     *
     * @param  array{from: string, to: string, group: string}  $period
     * @param  list<array{label: string, short: string, range: array{0: CarbonImmutable, 1: CarbonImmutable}}>|null  $buckets
     * @return array<string, mixed>
     */
    public function refundDetail(array $period, ?array $buckets = null): array
    {
        $buckets ??= $this->buckets($period);
        $range = [$buckets[0]['range'][0], $buckets[count($buckets) - 1]['range'][1]];

        $cohort = Refund::whereBetween('created_at', $range)->selectRaw('reason_type, customer_choice, status, COUNT(*) AS n')
            ->groupBy('reason_type', 'customer_choice', 'status')->toBase()->get();

        $items = RefundItem::join('refunds', 'refunds.id', '=', 'refund_items.refund_id')
            ->join('order_items', 'order_items.id', '=', 'refund_items.order_item_id')
            ->whereBetween('refunds.created_at', $range)
            ->selectRaw('order_items.product_name_snapshot AS name, refunds.status AS status, COUNT(DISTINCT refunds.id) AS n, SUM(refund_items.quantity) AS qty, SUM(refund_items.line_amount) AS amount')
            ->groupBy('order_items.product_name_snapshot', 'refunds.status')->toBase()->get();
        $products = $items->groupBy('name')->map(fn ($rows, $name) => ['name' => (string) $name] + $this->statusCounts($rows)
            + ['qty' => (int) $rows->sum('qty'), 'amount' => (int) $rows->sum('amount')])
            ->sortBy([['submitted', 'desc'], ['amount', 'desc'], ['name', 'asc']])->values()->all();

        $done = Refund::where('status', Refund::REFUNDED)->whereBetween('refunded_at', $range)
            ->get(['customer_choice', 'approved_amount', 'shipping_amount', 'return_fee', 'auto_refund_status', 'created_at', 'refunded_at']);
        $value = fn (Refund $r) => (int) $r->approved_amount + $r->shipping_amount - $r->return_fee;
        $paid = $done->where('customer_choice', 'refund');
        $vouchers = $done->where('customer_choice', 'voucher');

        $shipping = RefundReturn::whereBetween('issued_at', $range)->whereNotNull('waybill_id')->whereNotIn('status', RefundReturn::ISSUABLE)
            ->selectRaw('payer, COALESCE(SUM(fee), 0) AS total')->groupBy('payer')->toBase()->pluck('total', 'payer');

        $claimOrders = Refund::whereBetween('created_at', $range)->whereIn('status', Refund::CLAIMING)->distinct()->count('order_id');
        $paidOrders = Order::whereBetween('paid_at', $range)->count();

        return [
            'totals' => $this->statusCounts($cohort),
            'reasons' => array_map(fn (string $key) => ['name' => self::REASONS[$key]] + $this->statusCounts($cohort->where('reason_type', $key)), Refund::REASONS),
            'choices' => array_map(fn (string $key) => ['name' => self::CHOICES[$key]] + $this->statusCounts($cohort->where('customer_choice', $key)), Refund::CHOICES),
            'products' => $products,
            'money' => [
                'total' => $paid->sum($value),
                'midtrans' => $paid->where('auto_refund_status', 'done')->sum($value),
                'manual' => $paid->where('auto_refund_status', '!==', 'done')->sum($value),
                'return_fee_store' => (int) ($shipping['store'] ?? 0),
                'return_fee_customer' => (int) ($shipping['customer'] ?? 0),
                'voucher_count' => $vouchers->count(),
                'voucher_value' => $vouchers->sum($value),
                'resend_count' => $done->where('customer_choice', 'resend')->count(),
            ],
            'ratio' => ['claim_orders' => $claimOrders, 'paid_orders' => $paidOrders, 'percent' => $paidOrders ? round($claimOrders / $paidOrders * 100, 2) : null],
            'average_hours' => $done->isEmpty() ? null : (int) round($done->avg(fn (Refund $r) => $r->created_at->diffInMinutes($r->refunded_at) / 60)),
        ];
    }

    /**
     * @param  Collection<int, \stdClass>  $rows  baris berkolom `status` dan `n`
     * @return array{submitted: int, pending: int, approved: int, done: int, rejected: int, cancelled: int}
     */
    private function statusCounts(Collection $rows): array
    {
        $count = fn (array $statuses) => (int) $rows->whereIn('status', $statuses)->sum('n');

        return [
            'submitted' => (int) $rows->sum('n'), 'pending' => $count(Refund::OPEN), 'approved' => $count([Refund::APPROVED]),
            'done' => $count([Refund::REFUNDED]), 'rejected' => $count([Refund::REJECTED]), 'cancelled' => $count([Refund::CANCELLED]),
        ];
    }

    /**
     * Pesanan batal sebagai data tersendiri (D-131): dihitung di bulan pembatalan (`cancelled_at`), tidak dicampur ke angka penjualan
     * lain. Pesanan batal tidak masuk "Pendapatan kotor" (RevenueService::gross) dan dananya tidak ikut "Dana dikembalikan"; kolom
     * `refunded` memakai tanggal `refunded_at`, jadi bisa berbeda bulan dari pembatalannya.
     *
     * Per potongan periode, terbaru di atas; `pending` (menunggu dana) tidak terikat periode. Juga dipakai ekspor xlsx
     * (ReportController::export), jadi angka berkas sama dengan layar.
     *
     * @param  array{from: string, to: string, group: string}  $period
     * @param  list<array{label: string, short: string, range: array{0: CarbonImmutable, 1: CarbonImmutable}}>|null  $buckets
     * @return array{rows: list<array<string, int|string>>, pending: array{count: int, value: int}}
     */
    public function cancellations(array $period, ?array $buckets = null): array
    {
        $revenue = app(RevenueService::class);

        $rows = array_map(function (array $m) use ($revenue) {
            $r = Order::whereBetween('cancelled_at', $m['range'])
                ->selectRaw('COUNT(*) AS cancelled')
                ->selectRaw('COALESCE(SUM(CASE WHEN paid_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS paid_n')
                ->selectRaw('COALESCE(SUM(CASE WHEN paid_at IS NOT NULL THEN total ELSE 0 END), 0) AS paid_value')
                ->toBase()->first();

            return [
                'label' => $m['label'], 'cancelled' => (int) $r->cancelled, 'unpaid' => (int) $r->cancelled - (int) $r->paid_n,
                'paid' => (int) $r->paid_n, 'paid_value' => (int) $r->paid_value, 'refunded' => $revenue->cancellationRefunds($m['range']),
            ];
        }, array_reverse($buckets ?? $this->buckets($period)));

        $pending = Order::whereNotNull('cancelled_at')->where('payment_status', 'refund_pending')->selectRaw('COUNT(*) AS n, COALESCE(SUM(total), 0) AS v')->toBase()->first();

        return ['rows' => $rows, 'pending' => ['count' => (int) $pending->n, 'value' => (int) $pending->v]];
    }

    /**
     * Pendapatan per potongan periode untuk ekspor xlsx (D-130): angka grafik "Pendapatan per ..." (RevenueService, potongan yang sama),
     * tetapi terbaru di atas dan berlabel lengkap seperti tabel rekap lain.
     *
     * @param  array{from: string, to: string, group: string}  $period
     * @return list<array{label: string, gross: int, refunded: int, net: int, shipping_subsidy: int}>
     */
    public function revenueRows(array $period): array
    {
        $revenue = app(RevenueService::class);

        return array_map(fn (array $m) => [
            'label' => $m['label'],
            'gross' => $revenue->gross($m['range']),
            'refunded' => $revenue->refunded($m['range']),
            'net' => $revenue->net($m['range']),
            'shipping_subsidy' => $revenue->shippingSubsidy($m['range']),
        ], array_reverse($this->buckets($period)));
    }

    /**
     * Sepuluh produk teratas di periode yang dipilih, dengan perubahan peringkat dari periode pembanding (positif = naik, null = belum
     * terjual di pembanding).
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $previous
     * @return list<array{name: string, qty: int, revenue: int|null, rank_change: int|null}>
     */
    private function topProducts(array $range, array $previous, bool $money): array
    {
        $ranked = fn (array $r) => DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.payment_status', 'paid')->whereBetween('orders.paid_at', $r)
            ->groupBy('order_items.product_name_snapshot')
            ->selectRaw('order_items.product_name_snapshot as name, SUM(order_items.quantity) as qty, SUM(order_items.line_total) as revenue')
            ->orderByDesc($money ? 'revenue' : 'qty')->orderBy('name');
        $before = $ranked($previous)->pluck('name')->flip();

        $rows = [];
        foreach ($ranked($range)->limit(10)->get() as $i => $r) {
            $rows[] = [
                'name' => (string) $r->name, 'qty' => (int) $r->qty, 'revenue' => $money ? (int) $r->revenue : null,
                'rank_change' => $before->has($r->name) ? (int) $before[$r->name] - (int) $i : null,
            ];
        }

        return $rows;
    }

    /** @return array{active: int, ending_soon: int, rows: list<array<string, mixed>>} */
    private function vouchers(CarbonImmutable $now): array
    {
        $live = fn ($q) => $q->where('is_active', true)->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', $now))->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>=', $now));

        return [
            'active' => Voucher::where($live)->count(),
            'ending_soon' => Voucher::where($live)->whereBetween('ends_at', [$now, $now->addDays(7)])->count(),
            'rows' => Voucher::orderByDesc('used_count')->orderByDesc('id')->limit(10)->get()->map(fn (Voucher $v) => [
                'code' => $v->code,
                'value' => $v->type === 'percent' ? $v->value.'%' : 'Rp'.number_format((int) $v->value, 0, ',', '.'),
                'used' => (int) $v->used_count,
                'quota' => $v->quota,
                'status' => ! $v->is_active ? 'inactive' : ($v->ends_at && $v->ends_at->lt($now) ? 'ended' : ($v->starts_at && $v->starts_at->gt($now) ? 'upcoming' : 'live')),
                'ends_at' => $v->ends_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function campaigns(CarbonImmutable $now): array
    {
        return Campaign::orderByDesc('starts_at')->limit(8)->get()->map(fn (Campaign $c) => [
            'title' => $c->title,
            'is_flash' => $c->is_flash,
            'starts_at' => $c->starts_at->toIso8601String(),
            'ends_at' => $c->ends_at->toIso8601String(),
            'status' => ! $c->is_active ? 'inactive' : ($c->ends_at->lt($now) ? 'ended' : ($c->starts_at->gt($now) ? 'upcoming' : 'live')),
        ])->all();
    }

    /** @return list<array{type: string, published: int, draft: int}> */
    private function contents(): array
    {
        return PromoContent::get(['type', 'is_published'])->groupBy('type')->sortKeys()
            ->map(fn ($rows, $type) => ['type' => $type, 'published' => $rows->where('is_published', true)->count(), 'draft' => $rows->where('is_published', false)->count()])->values()->all();
    }
}
