<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Concerns\HasPublicId;
use App\Services\RoleService;
use App\Support\Impersonation;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property list<string>|null $mfa_recovery_codes
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'phone', 'phone_verified_at', 'mfa_totp_secret', 'mfa_totp_last_timestep', 'mfa_recovery_codes', 'apple_refresh_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicId, HasRoles, Notifiable;

    /** Sama dengan default kolom, supaya model baru (sebelum dimuat ulang) tidak dianggap tanpa kata sandi. */
    protected $attributes = ['has_password' => true];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'has_password' => 'boolean',
            'is_active' => 'boolean',
            'mfa_required' => 'boolean',
            'mfa_totp_secret' => 'encrypted',
            'mfa_totp_confirmed_at' => 'datetime',
            'mfa_email_enabled' => 'boolean',
            'mfa_recovery_codes' => 'array',
            'notification_muted' => 'array',
            'apple_refresh_token' => 'encrypted',
        ];
    }

    /** @return HasMany<CustomerAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<AppDevice, $this> Pemasangan aplikasi toko yang menerima push (D-224). */
    public function appDevices(): HasMany
    {
        return $this->hasMany(AppDevice::class);
    }

    /** @return HasMany<PushSubscription, $this> Perangkat staf yang mengaktifkan Web Push (D-202). */
    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function avatarUrl(): ?string
    {
        return $this->avatar_path ? '/storage/'.$this->avatar_path : null;
    }

    /** @return array<string, mixed> */
    public function accessProfile(): array
    {
        $this->unsetRelation('roles');
        $this->unsetRelation('permissions');
        $roles = $this->getRoleNames()->values();

        return [
            'id' => $this->public_id,
            'name' => $this->name,
            'email' => $this->email,
            // D-285: nama Super Admin yang sedang memakai akun ini, atau null.
            'impersonator' => ($by = Impersonation::id()) ? self::whereKey($by)->value('name') : null,
            'avatar_url' => $this->avatarUrl(),
            'role' => $roles->first(),
            // Nama tampilan role, termasuk role kustom buatan Super Admin (D-129).
            'role_label' => RoleService::roleLabel($this->roles->first()),
            'roles' => $roles,
            // `studio.shared` bukan izin Spatie: penanda bahwa akun ini menerima bagikan Studio Video (D-183), untuk menu dan rute.
            'permissions' => $this->getAllPermissions()->pluck('name')
                ->when(StudioVideoShare::where('user_id', $this->id)->exists(), fn ($p) => $p->push('studio.shared'))
                ->sort()->values(),
        ];
    }
}
