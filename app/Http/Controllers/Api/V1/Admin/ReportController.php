<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Reports\ReportAssistant;
use App\Services\Reports\ReportModelException;
use App\Services\ReportService;
use App\Traits\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    use ApiResponse;

    /**
     * Ekspor rekap Laporan sebagai xlsx (D-130, D-131): jenis => [nama sheet, nama berkas, kolom (kunci => judul)].
     * Judul kolom sama dengan tabel di layar. Hanya angka per periode, tanpa data pelanggan.
     */
    private const EXPORTS = [
        'returns' => ['Rekap Retur', 'rekap-retur', [
            'label' => 'Periode', 'submitted' => 'Pengajuan', 'returns' => 'Retur', 'claims' => 'Klaim', 'rejected' => 'Ditolak',
            'resend' => 'Kirim ulang', 'voucher' => 'Voucher', 'refunded_count' => 'Refund', 'refunded_return' => 'Dana retur',
            'refunded_claim' => 'Dana klaim', 'refunded_total' => 'Total dana',
        ]],
        'refunds' => ['Rincian Refund', 'rincian-refund-retur', [
            'section' => 'Bagian', 'name' => 'Rincian', 'submitted' => 'Pengajuan', 'pending' => 'Menunggu keputusan', 'approved' => 'Disetujui belum selesai',
            'done' => 'Selesai', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan', 'qty' => 'Jumlah barang', 'amount' => 'Rupiah',
        ]],
        'cancellations' => ['Pesanan Dibatalkan', 'pesanan-dibatalkan', [
            'label' => 'Periode', 'cancelled' => 'Dibatalkan', 'unpaid' => 'Belum dibayar', 'paid' => 'Sudah dibayar',
            'paid_value' => 'Nilai terbayar', 'refunded' => 'Dana dikembalikan',
        ]],
        'revenue' => ['Pendapatan', 'pendapatan', [
            'label' => 'Periode', 'gross' => 'Pendapatan kotor', 'refunded' => 'Dana dikembalikan', 'net' => 'Pendapatan bersih',
            'shipping_subsidy' => 'Subsidi ongkir',
        ]],
    ];

    public function index(Request $request, ReportService $reports): JsonResponse
    {
        return $this->success('Report retrieved.', $reports->build($request->user(), $this->period($request))
            + ['ai' => $request->user()->can('reports.view') ? ReportAssistant::status() : null]);
    }

    /** Ringkasan AI dari angka periode yang tampil (D-260). */
    public function ai(Request $request, ReportAssistant $assistant): JsonResponse
    {
        $period = $this->period($request);
        $prompt = $request->validate(['prompt' => ['required', 'string', 'max:300']])['prompt'];

        try {
            $report = $assistant->write($request->user(), $period, $prompt);
        } catch (ReportModelException $exception) {
            report($exception);

            return $this->error($exception->getMessage(), [], 503);
        }

        return $this->success('Report summary generated.', ['report' => $report, 'ai' => ReportAssistant::status()]);
    }

    /**
     * Periode tampil (tanggal Jakarta, kedua ujung termasuk) dan pengelompokannya. Tanpa parameter: bulan ini sampai hari ini, per hari.
     * Rentang paling panjang 366 hari; per hari 92 hari supaya grafik terbaca dan jumlah kueri terbatas.
     *
     * @return array{from: string, to: string, group: string}
     */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'group' => ['nullable', 'in:'.implode(',', array_keys(ReportService::GROUPS))],
        ]);
        $period = array_merge(ReportService::defaultPeriod(), array_filter($data));

        $days = CarbonImmutable::parse($period['from'])->diffInDays(CarbonImmutable::parse($period['to'])) + 1;
        $max = $period['group'] === 'day' ? ReportService::MAX_DAYS_DAILY : ReportService::MAX_DAYS;
        if ($days > $max) {
            throw ValidationException::withMessages(['to' => $period['group'] === 'day'
                ? "Per hari paling banyak {$max} hari. Pilih per minggu atau per bulan untuk rentang lebih panjang."
                : "Rentang paling panjang {$max} hari."]);
        }

        return $period;
    }

    /**
     * Rekap Laporan sebagai xlsx (`reports.view`, sama dengan yang melihat tabelnya). Berkas dibuat di folder sementara sistem lalu
     * dihapus setelah dikirim. Jenis dibatasi rute (returns, refunds, cancellations, revenue). Periode dan pengelompokan sama dengan yang tampil.
     */
    public function export(Request $request, ReportService $reports, string $kind): BinaryFileResponse
    {
        $period = $this->period($request);
        $rows = match ($kind) {
            'returns' => $reports->returns($period),
            'refunds' => $this->refundRows($reports->refundDetail($period)),
            'cancellations' => $reports->cancellations($period)['rows'],
            'revenue' => $reports->revenueRows($period),
            default => abort(404),
        };
        // Rekap retur dan pembatalan: hanya periode yang ada datanya, sama dengan yang tampil di layar.
        if (in_array($kind, ['returns', 'cancellations'], true)) {
            $rows = array_values(array_filter($rows, fn (array $row) => array_filter(array_diff_key($row, ['label' => null])) !== []));
        }
        [$sheet, $file, $columns] = self::EXPORTS[$kind];

        $path = tempnam(sys_get_temp_dir(), 'tuffero-report-');
        $writer = new Writer(new Options);
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName($sheet);
        $writer->getCurrentSheet()->setSheetView((new SheetView)->withFreezeRow(2));
        $headerStyle = (new Style)->withFontBold(true)->withFontColor(Color::WHITE)->withBackgroundColor('2E75B6');
        $writer->addRow(new Row(array_map(fn (string $title) => Cell::fromValue($title, $headerStyle), array_values($columns))));

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_map(fn (string $key) => $row[$key], array_keys($columns))));
        }

        $writer->close();

        AuditLog::record("report.{$kind}_export", $request->user(), $period + ['rows' => count($rows)], $request->user()->id);

        return response()->download($path, "{$file}-{$period['group']}-{$period['from']}-sd-{$period['to']}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Rincian refund sebagai baris xlsx; kolom yang tidak berlaku dibiarkan kosong.
     *
     * @param  array<string, mixed>  $detail
     * @return list<array<string, int|float|string>>
     */
    private function refundRows(array $detail): array
    {
        $blank = array_fill_keys(array_keys(self::EXPORTS['refunds'][2]), '');
        $row = fn (string $section, array $values) => array_merge($blank, ['section' => $section], array_intersect_key($values, $blank));

        $money = $detail['money'];
        $summary = [
            'Dana dikembalikan lewat Midtrans' => $money['midtrans'], 'Dana dikembalikan lewat transfer manual' => $money['manual'],
            'Total dana dikembalikan' => $money['total'], 'Ongkir kirim balik ditanggung Tuffero' => $money['return_fee_store'],
            'Ongkir kirim balik dipotong dari dana pelanggan' => $money['return_fee_customer'], 'Nilai voucher pengganti' => $money['voucher_value'],
        ];

        return [
            $row('Status', ['name' => 'Semua pengajuan'] + $detail['totals']),
            ...array_map(fn (array $r) => $row('Alasan', $r), $detail['reasons']),
            ...array_map(fn (array $r) => $row('Penyelesaian', $r), $detail['choices']),
            ...array_map(fn (array $r) => $row('Produk', $r), $detail['products']),
            ...array_map(fn (string $name, int $amount) => $row('Dana', ['name' => $name, 'amount' => $amount]), array_keys($summary), $summary),
            $row('Lainnya', ['name' => 'Voucher pengganti diberikan', 'qty' => $money['voucher_count']]),
            $row('Lainnya', ['name' => 'Kirim ulang selesai', 'qty' => $money['resend_count']]),
            $row('Lainnya', ['name' => 'Pesanan dengan pengajuan', 'qty' => $detail['ratio']['claim_orders']]),
            $row('Lainnya', ['name' => 'Pesanan dibayar', 'qty' => $detail['ratio']['paid_orders']]),
            $row('Lainnya', ['name' => 'Rata-rata jam sampai selesai', 'qty' => $detail['average_hours'] ?? '']),
        ];
    }
}
