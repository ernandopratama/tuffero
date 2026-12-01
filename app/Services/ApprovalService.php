<?php

namespace App\Services;

use App\Exceptions\ApprovalPending;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\InventoryStock;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Voucher;
use App\Models\Warehouse;
use App\Notifications\StaffEvent;
use App\Support\PermissionCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Persetujuan dua orang (D-186). Controller memanggil `check*()` sebelum menjalankan perubahan; bila berisiko, permintaan disimpan
 * dan ApprovalPending dilempar (202). Setelah disetujui akun lain pemegang `approvals.decide`, perubahan dijalankan atas nama
 * pengaju lewat service yang sama. Jalur otomatis (checkout, retur, seeder) tidak lewat sini.
 */
class ApprovalService
{
    public const TYPES = [
        'variant_price' => 'Harga varian turun lebih dari 30%',
        'stock_adjust' => 'Penyesuaian stok manual lebih dari 50 pcs',
        'stock_set' => 'Hitung ulang stok berselisih lebih dari 50 pcs',
        'voucher_create' => 'Voucher baru diskon besar',
        'voucher_update' => 'Voucher diubah menjadi diskon besar',
        'user_create' => 'Akun baru Super Admin atau Pemilik',
        'user_update' => 'Akun dijadikan Super Admin atau Pemilik',
    ];

    public const PRICE_DROP_PERCENT = 30;

    public const STOCK_LIMIT = 50;

    public const VOUCHER_PERCENT = 50;

    public const VOUCHER_AMOUNT = 500000;

    public const EXPIRE_HOURS = 72;

    private const ELEVATED_ROLES = [PermissionCatalog::SUPER_ADMIN, 'owner'];

    public function __construct(
        private StaffNotifier $notifier,
        private ProductService $products,
        private InventoryService $inventory,
        private PromoService $promo,
        private UserManagementService $users,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function checkVariant(ProductVariant $variant, array $data, User $actor): void
    {
        if (isset($data['price']) && (int) $data['price'] < $variant->price * (100 - self::PRICE_DROP_PERCENT) / 100) {
            $this->hold('variant_price', $variant, ['data' => $data], sprintf('Harga %s (%s) %s menjadi %s', $variant->product?->name, $variant->sku, self::rupiah($variant->price), self::rupiah((int) $data['price'])), $actor);
        }
    }

    public function checkStockAdjust(int $warehouseId, ProductVariant $variant, string $type, int $change, string $note, User $actor): void
    {
        if (abs($change) > self::STOCK_LIMIT) {
            $this->hold('stock_adjust', $variant, compact('warehouseId', 'type', 'change', 'note'), sprintf('Stok %s %s%d pcs (%s)', $variant->sku, $change > 0 ? '+' : '', $change, $note), $actor);
        }
    }

    /** Hitung ulang massal: varian yang selisihnya besar dijadikan permintaan, sisanya jalan. Mengembalikan permintaan atau null. */
    public function holdStockSet(int $warehouseId, ProductVariant $variant, int $target, string $note, User $actor): ?ApprovalRequest
    {
        $current = (int) InventoryStock::where(['warehouse_id' => $warehouseId, 'product_variant_id' => $variant->id])->value('quantity');

        if (abs($target - $current) <= self::STOCK_LIMIT) {
            return null;
        }

        return $this->store('stock_set', $variant, compact('warehouseId', 'target', 'note'), sprintf('Stok %s dihitung ulang %d menjadi %d pcs (%s)', $variant->sku, $current, $target, $note), $actor);
    }

    /** @param  array<string, mixed>  $data */
    public function checkVoucher(?Voucher $voucher, array $data, User $actor): void
    {
        $type = $data['type'] ?? $voucher?->type;
        $value = (int) ($data['value'] ?? $voucher?->value);
        $big = ($type === 'percent' && $value > self::VOUCHER_PERCENT) || ($type === 'fixed' && $value >= self::VOUCHER_AMOUNT);
        // Voucher lama yang sudah besar tidak ditahan bila nilainya tidak diubah.
        $changed = ! $voucher || (array_key_exists('value', $data) && (int) $data['value'] !== (int) $voucher->value) || (array_key_exists('type', $data) && $data['type'] !== $voucher->type);

        if ($big && $changed && ($data['kind'] ?? $voucher?->kind) !== Voucher::KIND_SHIPPING) {
            $label = $type === 'percent' ? "{$value}%" : self::rupiah($value);
            $this->hold($voucher ? 'voucher_update' : 'voucher_create', $voucher, ['data' => $data], sprintf('Voucher %s diskon %s', $data['code'] ?? $voucher?->code, $label), $actor);
        }
    }

    /** @param  array<string, mixed>  $data */
    public function checkUser(?User $user, array $data, User $actor): void
    {
        $role = $data['role'] ?? null;
        $elevates = in_array($role, self::ELEVATED_ROLES, true) && (! $user || $user->getRoleNames()->first() !== $role);

        if ($elevates) {
            // Password tidak pernah disimpan mentah di permintaan.
            if (! empty($data['password'])) {
                $data['password'] = Hash::make($data['password']);
            }
            $name = $user->name ?? ($data['name'] ?? '');
            $this->hold($user ? 'user_update' : 'user_create', $user, ['data' => $data], sprintf('%s %s menjadi %s', $user ? 'Akun' : 'Akun baru', $name, PermissionCatalog::SYSTEM_ROLES[$role]), $actor);
        }
    }

    public function decide(ApprovalRequest $approval, bool $approve, ?string $note, User $actor): ApprovalRequest
    {
        $this->expireDue();

        $result = DB::transaction(function () use ($approval, $approve, $note, $actor) {
            $approval = ApprovalRequest::whereKey($approval->id)->lockForUpdate()->firstOrFail();

            if ($approval->status !== ApprovalRequest::PENDING) {
                throw ValidationException::withMessages(['approval' => 'Permintaan ini sudah diputuskan atau kedaluwarsa.']);
            }
            if ($approval->requested_by_user_id === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Pengaju tidak bisa memutuskan permintaannya sendiri.']);
            }

            $approval->fill(['decided_by_user_id' => $actor->id, 'decision_note' => $note, 'decided_at' => now()]);

            if (! $approve) {
                $approval->status = ApprovalRequest::REJECTED;
            } else {
                try {
                    // Dijalankan di savepoint sendiri: bila gagal, perubahan batal tetapi keputusan "gagal" tetap tersimpan.
                    DB::transaction(fn () => $this->apply($approval));
                    $approval->status = ApprovalRequest::APPROVED;
                } catch (ValidationException|ModelNotFoundException $e) {
                    $approval->status = ApprovalRequest::FAILED;
                    $approval->error = mb_substr($e instanceof ValidationException ? collect($e->errors())->flatten()->first() : 'Data yang diubah sudah tidak ada.', 0, 255);
                }
            }

            $approval->save();
            // approval.approved, approval.rejected, atau approval.failed (label di auditActions.js).
            $action = 'approval.'.$approval->status;
            AuditLog::record($action, $approval, ['type' => $approval->type, 'summary' => $approval->summary, 'note' => $note, 'error' => $approval->error], $actor->id);

            return $approval;
        });

        if ($result->requester) {
            $this->notifier->toUser($result->requester, new StaffEvent('approval_decided', 'approval', $result->public_id, match ($result->status) {
                ApprovalRequest::APPROVED => 'Disetujui: '.$result->summary,
                ApprovalRequest::REJECTED => 'Ditolak: '.$result->summary,
                default => 'Gagal dijalankan: '.$result->summary,
            }, (string) ($result->error ?? $note)));
        }

        return $result;
    }

    /** Permintaan yang lewat 72 jam ditandai kedaluwarsa. */
    public function expireDue(): int
    {
        return ApprovalRequest::where('status', ApprovalRequest::PENDING)->where('expires_at', '<=', now())->update(['status' => ApprovalRequest::EXPIRED, 'updated_at' => now()]);
    }

    private function apply(ApprovalRequest $approval): void
    {
        $requester = $approval->requester ?? throw ValidationException::withMessages(['approval' => 'Akun pengaju sudah dihapus.']);
        $p = $approval->payload;

        match ($approval->type) {
            'variant_price' => $this->products->updateVariant(ProductVariant::findOrFail($approval->subject_id), $p['data'], $requester),
            'stock_adjust' => $this->inventory->adjust($p['warehouseId'], (int) $approval->subject_id, $p['type'], $p['change'], $p['note'], $requester),
            'stock_set' => $this->inventory->setQuantity($p['warehouseId'], (int) $approval->subject_id, $p['target'], $p['note'], $requester),
            'voucher_create' => $this->promo->createVoucher($p['data'], $requester),
            'voucher_update' => $this->promo->updateVoucher(Voucher::findOrFail($approval->subject_id), $p['data'], $requester),
            'user_create' => $this->users->create($p['data'], $requester),
            'user_update' => $this->users->update(User::findOrFail($approval->subject_id), $p['data'], $requester),
            default => throw ValidationException::withMessages(['approval' => 'Jenis pengajuan tidak dikenal.']),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws ApprovalPending
     */
    private function hold(string $type, ?Model $subject, array $payload, string $summary, User $actor): never
    {
        throw new ApprovalPending($this->store($type, $subject, $payload, $summary, $actor));
    }

    /** @param  array<string, mixed>  $payload */
    private function store(string $type, ?Model $subject, array $payload, string $summary, User $actor): ApprovalRequest
    {
        $approval = DB::transaction(function () use ($type, $subject, $payload, $summary, $actor) {
            $approval = ApprovalRequest::create([
                'type' => $type,
                'subject_type' => $subject ? $subject::class : null,
                'subject_id' => $subject?->getKey(),
                'payload' => $payload,
                'summary' => mb_substr($summary, 0, 255),
                'requested_by_user_id' => $actor->id,
                'status' => ApprovalRequest::PENDING,
                'expires_at' => now()->addHours(self::EXPIRE_HOURS),
            ]);
            AuditLog::record('approval.requested', $approval, ['type' => $type, 'summary' => $approval->summary], $actor->id);

            return $approval;
        });

        $this->notifier->toRoles(self::ELEVATED_ROLES, new StaffEvent('approval_requested', 'approval', $approval->public_id, 'Menunggu persetujuan: '.$approval->summary, 'Diajukan '.$actor->name), $actor);

        return $approval;
    }

    private static function rupiah(int $value): string
    {
        return 'Rp'.number_format($value, 0, ',', '.');
    }

    /** Nama gudang untuk tampilan permintaan stok. */
    public static function warehouseName(?int $id): ?string
    {
        return $id ? Warehouse::whereKey($id)->value('name') : null;
    }
}
