<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\User;
use App\Notifications\StaffEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Laporan masalah ke CS sebelum refund/retur (D-282): pelanggan melapor, CS (`refunds.process`) membuka form pengajuan atau menutup
 * laporan. Batas klaim dihitung sampai pelanggan melapor, jadi CS yang lambat tidak menghanguskan haknya. Lewat batas tanggapan,
 * sistem hanya mengingatkan staf; form tidak terbuka sendiri. Pengajuannya ditegakkan di RefundService.
 */
class ComplaintService
{
    /** Form yang dibuka CS berlaku sekian hari (D-282). */
    public const OPEN_DAYS = 3;

    /** Batas tanggapan CS bila `refund.review_sla_hours` kosong: 7 jam buka toko = 1 hari kerja. */
    private const DEFAULT_SLA_HOURS = 7;

    public function __construct(private RefundService $refunds, private OrderReviewService $hours, private StaffNotifier $notifier, private CustomerNotifier $customers) {}

    /**
     * Laporan pelanggan. Bila laporan pesanan ini masih berjalan, laporan itu yang dikembalikan (klik ganda tidak membuat dua laporan).
     *
     * @param  array{order_number: string, contact: string, reason_type: string, message: string}  $data
     * @return array{complaint: Complaint, created: bool}
     */
    public function report(array $data, ?string $ip): array
    {
        $order = Order::findForContact($data['order_number'], $data['contact']);

        if (! $order) {
            throw ValidationException::withMessages(['order' => 'not_found']);
        }

        return $this->create($order, $data['reason_type'], $data['message'], CarbonImmutable::now(), $ip, null);
    }

    /**
     * Laporan yang masuk langsung ke WhatsApp, email, atau telepon CS, dicatat staf dengan waktu pelanggan menghubungi kami.
     *
     * @param  array{order_number: string, reason_type: string, message: string, reported_at: string}  $data
     */
    public function record(array $data, User $actor): Complaint
    {
        $order = Order::where('order_number', $data['order_number'])->first();

        if (! $order) {
            throw ValidationException::withMessages(['order_number' => 'Pesanan tidak ditemukan.']);
        }

        $reportedAt = CarbonImmutable::parse($data['reported_at'], 'Asia/Jakarta')->utc();
        $received = $this->refunds->receivedAt($order);

        if ($received && $reportedAt->lt($received)) {
            throw ValidationException::withMessages(['reported_at' => 'Waktu laporan tidak boleh sebelum pesanan diterima.']);
        }

        try {
            ['complaint' => $complaint, 'created' => $created] = $this->create($order, $data['reason_type'], $data['message'], $reportedAt, null, $actor);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['order_number' => [
                'not_received' => 'Pesanan ini belum tercatat diterima.',
                'window_closed' => 'Batas klaim untuk jenis masalah ini sudah lewat pada waktu laporan itu.',
                'all_claimed' => 'Semua barang di pesanan ini sudah diajukan.',
            ][$e->errors()['order'][0] ?? ''] ?? 'Laporan tidak bisa dicatat.']);
        }

        if (! $created) {
            throw ValidationException::withMessages(['order_number' => "Pesanan ini masih punya laporan berjalan: {$complaint->complaint_number}."]);
        }

        return $complaint;
    }

    /** @return array{complaint: Complaint, created: bool} */
    private function create(Order $found, string $reason, string $message, CarbonImmutable $reportedAt, ?string $ip, ?User $actor): array
    {
        return DB::transaction(function () use ($found, $reason, $message, $reportedAt, $ip, $actor) {
            $order = Order::whereKey($found->id)->lockForUpdate()->firstOrFail();

            if ($existing = Complaint::active()->where('order_id', $order->id)->first()) {
                return ['complaint' => $existing, 'created' => false];
            }

            if ($problem = $this->refunds->problem($order, $reason, $reportedAt)) {
                throw ValidationException::withMessages(['order' => $problem]);
            }

            if (! $this->refunds->hasClaimableItems($order)) {
                throw ValidationException::withMessages(['order' => 'all_claimed']);
            }

            $complaint = Complaint::create([
                'complaint_number' => $this->number(), 'order_id' => $order->id, 'status' => Complaint::WAITING, 'reason_type' => $reason, 'message' => $message,
                'reported_at' => $reportedAt, 'recorded_by_user_id' => $actor?->id, 'due_at' => $this->hours->dueAt(now(), OrderReviewService::setting('refund.review_sla_hours', self::DEFAULT_SLA_HOURS)), 'ip_address' => $ip,
            ]);

            if ($actor) {
                AuditLog::record('complaint.recorded', $complaint, ['complaint' => $complaint->complaint_number, 'order' => $order->order_number, 'reported_at' => $reportedAt->toIso8601String()], $actor->id);
            }

            $this->notify(['customer-service'], 'complaint_submitted', $complaint, "Laporan {$complaint->complaint_number} menunggu tanggapan CS", "Pesanan {$order->order_number}", $actor);
            $this->customers->complaint($complaint, 'submitted');

            return ['complaint' => $complaint, 'created' => true];
        }, 3);
    }

    /** CS membuka form pengajuan. Form yang kedaluwarsa bisa dibuka lagi, selama tidak ada laporan lain yang berjalan. */
    public function open(Complaint $complaint, User $actor): Complaint
    {
        return $this->step($complaint, function (Complaint $locked) use ($actor) {
            if ($locked->status !== Complaint::WAITING && ! $locked->isExpired()) {
                $this->changed();
            }

            if ($locked->isExpired() && Complaint::active()->where('order_id', $locked->order_id)->exists()) {
                throw ValidationException::withMessages(['complaint' => 'Pesanan ini punya laporan lain yang masih berjalan.']);
            }

            $reopened = $locked->opened_at !== null;
            $locked->update(['status' => Complaint::OPENED, 'opened_by_user_id' => $actor->id, 'opened_at' => now(), 'expires_at' => now()->addDays(self::OPEN_DAYS)]);
            AuditLog::record('complaint.opened', $locked, ['complaint' => $locked->complaint_number, 'order' => $locked->order->order_number, 'expires_at' => $locked->expires_at->toIso8601String(), 'reopened' => $reopened], $actor->id);
            $this->customers->complaint($locked, 'opened');
        });
    }

    /** Selesai tanpa pengajuan. Bukan penolakan refund: pelanggan boleh melapor lagi selama batas klaimnya belum lewat. */
    public function close(Complaint $complaint, string $reason, User $actor): Complaint
    {
        return $this->step($complaint, function (Complaint $locked) use ($reason, $actor) {
            if ($locked->status !== Complaint::WAITING) {
                $this->changed();
            }

            $locked->update(['status' => Complaint::CLOSED, 'closed_by_user_id' => $actor->id, 'closed_at' => now(), 'closed_reason' => $reason]);
            AuditLog::record('complaint.closed', $locked, ['complaint' => $locked->complaint_number, 'order' => $locked->order->order_number, 'reason' => $reason], $actor->id);
            // Alasan staf tidak ikut dikirim (bisa berisi catatan internal).
            $this->customers->complaint($locked, 'closed');
        });
    }

    /** Sekali per laporan: CS belum menanggapi sampai batasnya. */
    public function remindOverdue(): int
    {
        $count = 0;

        Complaint::with('order:id,order_number')->where('status', Complaint::WAITING)->whereNull('overdue_notified_at')->where('due_at', '<', now())
            ->eachById(function (Complaint $complaint) use (&$count) {
                $complaint->update(['overdue_notified_at' => now()]);
                $this->notify(['customer-service', 'store-admin', 'super-admin'], 'complaint_overdue', $complaint, "Laporan {$complaint->complaint_number} belum ditanggapi CS", "Pesanan {$complaint->order->order_number}");
                $count++;
            });

        return $count;
    }

    /** @param  callable(Complaint): void  $action */
    private function step(Complaint $complaint, callable $action): Complaint
    {
        return DB::transaction(function () use ($complaint, $action) {
            // Pesanan dikunci lebih dulu, urutan yang sama dengan laporan dan pengajuan baru.
            Order::whereKey($complaint->order_id)->lockForUpdate()->firstOrFail();
            $locked = Complaint::whereKey($complaint->id)->lockForUpdate()->firstOrFail();
            $action($locked);

            return $locked;
        }, 3);
    }

    private function changed(): never
    {
        throw ValidationException::withMessages(['complaint' => 'Status laporan sudah berubah. Muat ulang halaman.']);
    }

    /** @param  list<string>  $roles */
    private function notify(array $roles, string $event, Complaint $complaint, string $title, string $excerpt, ?User $except = null): void
    {
        $this->notifier->toRoles($roles, new StaffEvent($event, 'complaint', $complaint->complaint_number, $title, $excerpt), $except);
    }

    private function number(): string
    {
        do {
            $number = 'KM'.now()->format('ym').'-'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while (Complaint::where('complaint_number', $number)->exists());

        return $number;
    }
}
