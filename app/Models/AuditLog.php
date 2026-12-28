<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use App\Services\SecurityAlertService;
use App\Support\Impersonation;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property array<string, mixed>|null $changes
 * @property int|null $impersonator_user_id
 */
#[Fillable(['actor_user_id', 'impersonator_user_id', 'action', 'auditable_type', 'auditable_id', 'changes', 'ip_address', 'user_agent'])]
class AuditLog extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    /** Riwayat masuk dan keluar staf (D-176): data pribadi, dihapus setelah LOGIN_KEEP_DAYS. Entri lain tidak dihapus. */
    public const LOGIN_ACTIONS = ['auth.login', 'auth.logout'];

    public const LOGIN_KEEP_DAYS = 90;

    protected static function booted(): void
    {
        // D-285: satu tempat, jadi semua aksi selama masuk-sebagai ikut tertandai.
        static::creating(function (self $log) {
            $log->impersonator_user_id ??= Impersonation::id();
        });
        static::created(fn (self $log) => app(SecurityAlertService::class)->handle($log));
    }

    /**
     * @param  array<string, mixed>  $changes  Tanpa password atau secret.
     */
    public static function record(string $action, Model $target, array $changes = [], ?int $actorId = null): self
    {
        return self::create([
            'actor_user_id' => $actorId,
            'action' => $action,
            'auditable_type' => $target::class,
            'auditable_id' => $target->getKey(),
            'changes' => $changes ?: null,
            'ip_address' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 255) ?: null,
        ]);
    }

    /**
     * Menyimpan perubahan model dan mencatat nilai lama dan baru. Tanpa catatan bila tidak ada yang berubah.
     *
     * @param  array<string, mixed>  $data
     */
    public static function saveWithAudit(Model $model, array $data, string $action, User $actor): void
    {
        $model->fill($data);

        $changes = [];
        foreach ($model->getDirty() as $field => $new) {
            $changes[$field] = ['old' => $model->getOriginal($field), 'new' => $model->getAttribute($field)];
        }

        $model->save();

        if ($changes) {
            self::record($action, $model, $changes, $actor->id);
        }
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function impersonator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'impersonator_user_id');
    }

    /**
     * Data sasaran log; dipakai untuk menampilkan ID publiknya (D-143). Kosong bila datanya sudah dihapus.
     *
     * @return MorphTo<Model, $this>
     */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }
}
