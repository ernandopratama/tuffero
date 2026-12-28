<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\PrivacyRequest;
use App\Models\ProductReview;
use App\Models\Refund;
use App\Models\Shipment;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Models\User;
use App\Models\VoucherClaim;
use App\Notifications\PrivacyRequestUpdate;
use App\Notifications\StaffEvent;
use App\Services\Auth\AppleSignIn;
use App\Services\Shipping\DeliveryProofService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Permintaan data pribadi (D-186, UU PDP). Salinan data: berkas JSON di disk privat, diunduh pemilik akun dari halaman Akun
 * selama 7 hari. Hapus: akun, alamat, klaim voucher, sesi dihapus; pesanan tetap disimpan untuk pembukuan dengan nama, email,
 * nomor HP, alamat jalan, dan IP disamarkan. Ditolak bila masih ada pesanan berjalan atau refund aktif.
 */
class PrivacyService
{
    private const ACTIVE_ORDERS = [Order::PENDING_PAYMENT, Order::AWAITING_APPROVAL, Order::PAID, Order::PROCESSING, Order::SHIPPED];

    private const ACTIVE_REFUNDS = [Refund::SUBMITTED, Refund::AWAITING_EVIDENCE, Refund::UNDER_REVIEW, Refund::APPROVED];

    public const ERASED_NAME = 'Pelanggan terhapus';

    public function __construct(private StaffNotifier $notifier, private ProductReviewService $reviews, private AppleSignIn $apple, private DeliveryProofService $proofs, private RefundService $refunds) {}

    public function request(User $customer, string $type, string $channel, ?string $note, ?User $recordedBy = null): PrivacyRequest
    {
        if ($customer->getRoleNames()->isNotEmpty()) {
            throw ValidationException::withMessages(['type' => 'Permintaan data hanya untuk akun pelanggan.']);
        }

        $request = DB::transaction(function () use ($customer, $type, $channel, $note, $recordedBy) {
            User::whereKey($customer->id)->lockForUpdate()->first();

            if (PrivacyRequest::where('user_id', $customer->id)->where('type', $type)->where('status', PrivacyRequest::PENDING)->exists()) {
                throw ValidationException::withMessages(['type' => 'Permintaan yang sama masih diproses.']);
            }

            $request = PrivacyRequest::create([
                'user_id' => $customer->id,
                'customer_label' => self::label($customer),
                'type' => $type,
                'channel' => $channel,
                'note' => $note,
                'recorded_by_user_id' => $recordedBy?->id,
                'status' => PrivacyRequest::PENDING,
                'due_at' => now()->addDays(PrivacyRequest::DUE_DAYS),
            ]);
            AuditLog::record('privacy.requested', $request, ['type' => $type, 'channel' => $channel], $recordedBy->id ?? $customer->id);

            return $request;
        });

        $this->notifier->toRoles(['super-admin'], new StaffEvent('privacy_request', 'privacy', $request->public_id,
            ($type === PrivacyRequest::EXPORT ? 'Permintaan salinan data: ' : 'Permintaan hapus akun: ').$request->customer_label,
            'Tenggat '.$request->due_at->timezone(VisitorTracker::TZ)->format('j M Y H:i').' WIB'));

        return $request;
    }

    public function export(PrivacyRequest $request, User $actor): PrivacyRequest
    {
        $customer = $this->pendingCustomer($request, PrivacyRequest::EXPORT);
        $path = "privacy/{$request->public_id}.json";
        Storage::disk('local')->put($path, json_encode($this->collect($customer), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        DB::transaction(function () use ($request, $actor, $path) {
            $request->update([
                'status' => PrivacyRequest::COMPLETED,
                'decided_by_user_id' => $actor->id,
                'export_path' => $path,
                'export_expires_at' => now()->addDays(PrivacyRequest::EXPORT_DAYS),
                'completed_at' => now(),
            ]);
            AuditLog::record('privacy.exported', $request, ['expires_at' => $request->export_expires_at->toIso8601String()], $actor->id);
        });

        Notification::route('mail', $customer->email)->notify(new PrivacyRequestUpdate($customer->name, 'export'));

        return $request;
    }

    public function erase(PrivacyRequest $request, User $actor): PrivacyRequest
    {
        $customer = $this->pendingCustomer($request, PrivacyRequest::ERASE);
        [$name, $email] = [$customer->name, $customer->email];
        // D-224: refresh token Apple dibaca sebelum akun dihapus; akses dicabut setelah transaksi selesai (wajib Apple).
        $appleToken = $customer->apple_refresh_token;

        DB::transaction(function () use ($request, $actor, $customer) {
            User::whereKey($customer->id)->lockForUpdate()->first();
            $orders = Order::where('user_id', $customer->id)->get(['id', 'status', 'shipping_address']);

            if ($orders->whereIn('status', self::ACTIVE_ORDERS)->isNotEmpty()) {
                throw ValidationException::withMessages(['request' => 'Masih ada pesanan yang berjalan. Tunggu pesanan selesai atau dibatalkan, lalu proses lagi.']);
            }
            if (Complaint::active()->whereIn('order_id', $orders->pluck('id'))->exists()) {
                throw ValidationException::withMessages(['request' => 'Masih ada laporan masalah yang berjalan. Selesaikan laporan dulu, lalu proses lagi.']);
            }

            if (Refund::whereIn('order_id', $orders->pluck('id'))->whereIn('status', self::ACTIVE_REFUNDS)->exists()) {
                throw ValidationException::withMessages(['request' => 'Masih ada refund yang diproses. Selesaikan refund dulu, lalu proses lagi.']);
            }

            foreach ($orders as $order) {
                $address = (array) $order->shipping_address;
                DB::table('orders')->where('id', $order->id)->update([
                    'customer_name' => self::ERASED_NAME,
                    'customer_email' => "terhapus-{$order->id}@invalid.tuffero",
                    'customer_phone' => '0',
                    'ip_address' => null,
                    // Kota, provinsi, dan kode pos tetap untuk laporan wilayah dan pajak; jalan, penerima, nomor, dan titik peta dihapus.
                    'shipping_address' => json_encode(array_intersect_key($address, array_flip(['city', 'district', 'province', 'postal_code']))),
                    'updated_at' => now(),
                ]);
            }

            $ids = $orders->pluck('id');
            DB::table('refund_returns')->whereIn('refund_id', DB::table('refunds')->whereIn('order_id', $ids)->select('id'))->update(['pickup_address' => json_encode(['street' => '[dihapus atas permintaan pelanggan]'])]);
            // Chat CS dihapus seluruhnya, juga chat tamu yang tersambung ke pesanan akun ini (D-283).
            app(SupportChatService::class)->purge(SupportChat::where('user_id', $customer->id)->orWhereIn('order_id', $ids));
            DB::table('complaints')->whereIn('order_id', $ids)->update(['message' => '[dihapus atas permintaan pelanggan]', 'closed_reason' => null, 'ip_address' => null]);
            DB::table('refunds')->whereIn('order_id', $ids)->update(['requester_email' => 'terhapus@invalid.tuffero', 'requester_phone' => null, 'description' => '[dihapus atas permintaan pelanggan]', 'ip_address' => null, 'user_agent' => null]);
            DB::table('voucher_redemptions')->whereIn('order_id', $ids)->update(['customer_phone' => '0']);
            // Ulasan produk pelanggan ini (bintang, teks, foto) dihapus seluruhnya; berkas foto dihapus setelah commit (12 Des 2026).
            $this->reviews->deleteReviews(ProductReview::whereIn('order_item_id', DB::table('order_items')->whereIn('order_id', $ids)->select('id'))->get());
            VoucherClaim::where('user_id', $customer->id)->delete();
            // Foto bukti terima kurir bisa memperlihatkan penerima dan rumahnya: berkas dihapus setelah commit (D-234).
            Shipment::whereIn('order_id', $ids)->whereNotNull('delivery_proofs')->get()->each(fn (Shipment $shipment) => $this->proofs->forget($shipment));
            // Foto dan video bukti refund bisa memperlihatkan alamat di label paket (D-244).
            Refund::whereIn('order_id', $ids)->whereNotNull('evidence_files')->get()->each(fn (Refund $refund) => $this->refunds->forgetEvidence($refund));

            $request->update(['status' => PrivacyRequest::COMPLETED, 'decided_by_user_id' => $actor->id, 'completed_at' => now()]);
            AuditLog::record('privacy.erased', $request, ['orders_anonymized' => $ids->count()], $actor->id);

            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $customer->id)->delete();
            }
            $customer->tokens()->delete();
            $customer->notifications()->delete();
            $customer->delete();
        });

        $this->apple->revoke($appleToken);
        Notification::route('mail', $email)->notify(new PrivacyRequestUpdate($name, 'erase'));

        return $request;
    }

    public function reject(PrivacyRequest $request, string $note, User $actor): PrivacyRequest
    {
        $customer = $this->pendingCustomer($request, $request->type);

        DB::transaction(function () use ($request, $note, $actor) {
            $request->update(['status' => PrivacyRequest::REJECTED, 'decided_by_user_id' => $actor->id, 'decision_note' => $note, 'completed_at' => now()]);
            AuditLog::record('privacy.rejected', $request, ['note' => $note], $actor->id);
        });

        Notification::route('mail', $customer->email)->notify(new PrivacyRequestUpdate($customer->name, 'rejected', $note));

        return $request;
    }

    /**
     * Isi salinan data: profil, alamat, pesanan dan itemnya, refund, klaim voucher.
     *
     * @return array<string, mixed>
     */
    public function collect(User $customer): array
    {
        $orders = Order::with('items')->where('user_id', $customer->id)->orderBy('id')->get();

        return [
            'dibuat' => now()->toIso8601String(),
            'profil' => $customer->only(['name', 'email', 'username', 'phone', 'created_at', 'email_verified_at']),
            'alamat' => $customer->addresses()->get()->map(fn ($a) => collect($a->toArray())->except(['id', 'user_id']))->all(),
            'pesanan' => $orders->map(fn (Order $o) => [
                'nomor' => $o->order_number,
                'tanggal' => $o->created_at->toIso8601String(),
                'status' => $o->status,
                'nama' => $o->customer_name,
                'email' => $o->customer_email,
                'nomor_hp' => $o->customer_phone,
                'alamat_kirim' => $o->shipping_address,
                'kurir' => trim($o->shipping_courier.' '.$o->shipping_service),
                'subtotal' => $o->subtotal,
                'diskon' => $o->discount_total,
                'ongkir' => $o->shipping_fee,
                'total' => $o->total,
                'item' => $o->items->map(fn ($i) => ['produk' => trim($i->product_name_snapshot.' '.$i->variant_name_snapshot), 'jumlah' => $i->quantity, 'harga' => $i->unit_price])->all(),
            ])->all(),
            'laporan' => Complaint::whereIn('order_id', $orders->pluck('id'))->get(['complaint_number', 'status', 'reason_type', 'message', 'reported_at'])->toArray(),
            // Tanpa nama staf yang membalas.
            'chat_cs' => SupportChatMessage::whereHas('chat', fn ($query) => $query->where('user_id', $customer->id))->where('sender', '!=', SupportChatMessage::SYSTEM)
                ->orderBy('id')->get(['sender', 'type', 'body', 'created_at'])->toArray(),
            'refund' => Refund::whereIn('order_id', $orders->pluck('id'))->get(['refund_number', 'status', 'reason_type', 'requested_amount', 'approved_amount', 'created_at'])->toArray(),
            'voucher_diklaim' => VoucherClaim::with('voucher:id,code')->where('user_id', $customer->id)->get()->map(fn ($c) => $c->voucher?->code)->filter()->values()->all(),
        ];
    }

    public static function label(User $customer): string
    {
        $mask = fn (string $v) => mb_substr($v, 0, 1).'***';
        [$local, $domain] = array_pad(explode('@', (string) $customer->email, 2), 2, '');

        return mb_substr($mask((string) $customer->name).' · '.$mask($local).($domain ? '@'.$domain : ''), 0, 190);
    }

    private function pendingCustomer(PrivacyRequest $request, string $type): User
    {
        if ($request->status !== PrivacyRequest::PENDING || $request->type !== $type) {
            throw ValidationException::withMessages(['request' => 'Permintaan ini sudah diproses.']);
        }

        return $request->user ?? throw ValidationException::withMessages(['request' => 'Akun pelanggan sudah tidak ada.']);
    }
}
