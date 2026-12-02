<?php

namespace App\Services;

use App\Models\AkcAccountMetric;
use App\Models\AkcProfile;
use App\Models\AkcResearch;
use App\Models\AkcStory;
use App\Models\AkcStoryMetric;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Ringkasan modul Alur Kisah Cerita (D-188), bentuk datanya sama dengan DashboardService supaya halaman Ringkasan Tuffero
 * bisa dipakai ulang. Hanya membaca tabel `akc_*`; tidak ada data Tuffero di sini.
 */
class AkcOverviewService
{
    private const TZ = 'Asia/Jakarta';

    private const WEEKS = 8;

    private CarbonImmutable $local;

    public function __construct()
    {
        $this->local = CarbonImmutable::now(self::TZ);
    }

    /** @return array<string, mixed> */
    public function build(User $user): array
    {
        $count = AkcStory::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n);
        $n = fn (string $status) => $count[$status] ?? 0;
        $month = [$this->local->startOfMonth()->utc(), $this->local->endOfMonth()->utc()];
        $postedMonth = AkcStory::where('status', AkcStory::POSTED)->whereBetween('posted_at', $month)->count();

        $attention = $this->attention($user, $n);

        return [
            'role' => 'admin-akc',
            'generated_at' => now()->toIso8601String(),
            'attention' => $attention,
            'summary' => $attention === [] ? 'Semua cerita sudah tertangani. Saatnya menulis cerita baru.' : implode('. ', array_map(fn (array $a) => $a['text'], $attention)).'.',
            'kpis' => [
                $this->kpi('draft', 'Draf', $n(AkcStory::DRAFT), 'edit', 'neutral', $n(AkcStory::REJECTED) > 0 ? $n(AkcStory::REJECTED).' ditolak perlu direvisi' : 'Belum diajukan'),
                $this->kpi('in_review', 'Menunggu persetujuan', $n(AkcStory::IN_REVIEW), 'clock', 'warn', 'Diputuskan Pemilik atau Super Admin'),
                $this->kpi('approved', 'Siap diposting', $n(AkcStory::APPROVED), 'check', 'ok', 'Disetujui, belum tayang'),
                [...$this->kpi('posted_month', 'Diposting bulan ini', $postedMonth, 'chart', 'neutral', $n(AkcStory::POSTED).' cerita diposting sejak awal'), 'spark' => $this->postedWeekly()],
            ],
            'chart' => $this->chart($user),
            'gauge' => null,
            'lists' => array_values(array_filter([
                $user->can('akc.approve') ? $this->reviewQueue() : null,
                $user->can('akc.manage') ? $this->revisionList() : null,
                $this->researchList(),
                $this->postedList($user),
            ])),
            'store_hours' => null,
            'service_stats' => [],
            'business_stats' => [],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function attention(User $user, callable $n): array
    {
        $items = [];
        $add = function (string $key, int $count, string $text, string $tone, string $to) use (&$items) {
            if ($count > 0) {
                $items[] = ['key' => $key, 'text' => str_replace(':n', (string) $count, $text), 'tone' => $tone, 'count' => $count, 'to' => $to, 'covered' => 0, 'overlap' => false];
            }
        };

        if ($user->can('akc.approve')) {
            $add('akc_review', $n(AkcStory::IN_REVIEW), ':n cerita menunggu keputusan Anda', 'warn', 'AdminAkcStories');
        }
        if ($user->can('akc.manage')) {
            $add('akc_revise', $n(AkcStory::REJECTED), ':n cerita ditolak perlu direvisi', 'bad', 'AdminAkcStories');
            $add('akc_post', $n(AkcStory::APPROVED), ':n cerita disetujui menunggu diposting', 'warn', 'AdminAkcStories');
            if (blank(AkcProfile::current()->niche)) {
                $items[] = ['key' => 'akc_niche', 'text' => 'Profil Niche belum diisi, Riset AI belum bisa berjalan', 'tone' => 'warn', 'count' => 1, 'to' => 'AdminAkcProfile', 'covered' => 0, 'overlap' => false];
            }
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function kpi(string $key, string $label, int $value, string $icon, string $tone, string $foot): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'format' => 'number', 'icon' => $icon, 'tone' => $tone, 'delta' => null, 'foot' => $foot, 'spark' => null];
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> awal dan akhir tiap minggu (Senin) dalam UTC, terlama dulu */
    private function weeks(): array
    {
        return array_map(function (int $i) {
            $start = $this->local->startOfWeek()->subWeeks($i);

            return [$start->utc(), $start->endOfWeek()->utc()];
        }, range(self::WEEKS - 1, 0));
    }

    /** @return list<int> */
    private function postedWeekly(): array
    {
        return array_map(fn (array $week) => AkcStory::where('status', AkcStory::POSTED)->whereBetween('posted_at', $week)->count(), $this->weeks());
    }

    /** @return list<string> */
    private function weekLabels(): array
    {
        return array_map(fn (array $week) => $week[0]->setTimezone(self::TZ)->locale('id')->translatedFormat('j M'), $this->weeks());
    }

    /**
     * Grafik followers per minggu dari Metrik (nilai terakhir yang dicatat sampai akhir minggu itu). Bila belum ada catatan
     * atau akun tidak boleh melihat metrik, tampilkan jumlah cerita yang diposting per minggu.
     *
     * @return array<string, mixed>
     */
    private function chart(User $user): array
    {
        $weeks = $this->weeks();
        $base = ['range' => self::WEEKS.' minggu terakhir', 'format' => 'number', 'labels' => $this->weekLabels(), 'axis_labels' => null];

        if ($user->can('akc.metrics') && AkcAccountMetric::exists()) {
            $values = array_map(fn (array $week) => AkcAccountMetric::whereDate('period_end', '<=', $week[1]->setTimezone(self::TZ)->toDateString())
                ->orderByDesc('period_end')->orderBy('period_days')->value('followers_total'), $weeks);
            // Minggu sebelum catatan pertama dibuang supaya grafik tidak terlihat tumbuh dari nol.
            $first = (int) array_key_first(array_filter($values, fn ($v) => $v !== null));

            return [...$base, 'title' => 'Followers @alurkisahcerita', 'range' => 'Dari Metrik, per minggu', 'no_total' => true,
                'labels' => array_slice($base['labels'], $first), 'series' => [['key' => 'followers', 'name' => 'Followers', 'values' => array_map('intval', array_slice($values, $first))]]];
        }

        return [...$base, 'title' => 'Cerita diposting', 'series' => [['key' => 'posted', 'name' => 'Diposting', 'values' => $this->postedWeekly()]]];
    }

    /** @return array<string, mixed> */
    private function listData(string $key, string $title, ?string $subtitle, array $rows, string $empty, ?array $more): array
    {
        return ['key' => $key, 'title' => $title, 'subtitle' => $subtitle, 'rows' => $rows, 'empty' => $empty, 'more' => $more];
    }

    private function label(AkcStory $story): string
    {
        return '#'.$story->number.' '.$story->title;
    }

    /** @return array<string, mixed> */
    private function reviewQueue(): array
    {
        $rows = AkcStory::with('creator:id,name')->where('status', AkcStory::IN_REVIEW)->orderBy('submitted_at')->limit(3)->get()->map(fn (AkcStory $s) => [
            'icon' => 'clock', 'tone' => 'warn', 'title' => $this->label($s), 'subtitle' => (AkcStory::FORMATS[$s->format] ?? $s->format).($s->creator ? ' · '.$s->creator->name : ''),
            'at' => $s->submitted_at?->toIso8601String(), 'chip' => ['text' => 'Diajukan', 'tone' => 'warn'], 'to' => 'AdminAkcStories', 'query' => ['status' => AkcStory::IN_REVIEW],
        ])->all();

        return $this->listData('akc_review_queue', 'Menunggu keputusan', 'Setujui atau tolak sebelum diposting', $rows, 'Tidak ada cerita yang menunggu.', ['label' => 'Lihat semua yang diajukan', 'to' => 'AdminAkcStories', 'query' => ['status' => AkcStory::IN_REVIEW]]);
    }

    /** @return array<string, mixed> */
    private function revisionList(): array
    {
        $rows = AkcStory::where('status', AkcStory::REJECTED)->orderByDesc('reviewed_at')->limit(3)->get()->map(fn (AkcStory $s) => [
            'kind' => 'alert', 'icon' => 'undo', 'tone' => 'bad', 'title' => $this->label($s), 'subtitle' => $s->review_note ? 'Catatan: '.$s->review_note : 'Ditolak tanpa catatan', 'wrap' => true, 'to' => 'AdminAkcStories', 'query' => ['status' => AkcStory::REJECTED],
        ])->all();

        return $this->listData('akc_revise', 'Perlu revisi', 'Cerita yang ditolak', $rows, 'Tidak ada cerita yang ditolak.', null);
    }

    /** @return array<string, mixed> */
    private function researchList(): array
    {
        $rows = AkcResearch::latest('id')->limit(3)->get()->map(fn (AkcResearch $r) => [
            'icon' => 'sparkles', 'tone' => 'neutral', 'title' => $r->title, 'subtitle' => $r->origin === AkcResearch::SCHEDULED ? 'Otomatis mingguan' : 'Diminta manual',
            'at' => $r->created_at?->toIso8601String(), 'to' => 'AdminAkcResearch',
        ])->all();

        return $this->listData('akc_research', 'Riset terbaru', 'Ide dan tren dari Riset AI', $rows, 'Belum ada riset. Isi Profil Niche lalu tekan Riset ide.', ['label' => 'Buka Riset AI', 'to' => 'AdminAkcResearch']);
    }

    /** @return array<string, mixed> */
    private function postedList(User $user): array
    {
        $stories = AkcStory::where('status', AkcStory::POSTED)->orderByDesc('posted_at')->limit(3)->get();
        $views = $user->can('akc.metrics')
            ? AkcStoryMetric::whereIn('akc_story_id', $stories->pluck('id'))->orderByDesc('measured_on')->get()->unique('akc_story_id')->pluck('views', 'akc_story_id')
            : collect();

        $rows = $stories->map(fn (AkcStory $s) => [
            'icon' => 'check', 'tone' => 'ok', 'title' => $this->label($s), 'subtitle' => AkcStory::FORMATS[$s->format] ?? $s->format, 'at' => $s->posted_at?->toIso8601String(),
            'to' => $user->can('akc.metrics') ? 'AdminAkcMetrics' : 'AdminAkcStories',
            ...($views->get($s->id) !== null ? ['chip' => ['text' => number_format((int) $views->get($s->id), 0, ',', '.').' views', 'tone' => 'ok']] : []),
        ])->all();

        return $this->listData('akc_posted', 'Baru diposting', null, $rows, 'Belum ada cerita yang diposting.', $user->can('akc.metrics') ? ['label' => 'Buka Metrik', 'to' => 'AdminAkcMetrics'] : null);
    }
}
