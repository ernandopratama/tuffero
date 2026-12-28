<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonInterface|null $shipped_at
 * @property list<string>|null $delivery_proofs
 */
#[Fillable(['provider', 'provider_order_id', 'tracking_id', 'courier_code', 'service_code', 'waybill_id', 'routing_code', 'note', 'status', 'shipping_fee', 'shipped_at', 'delivered_at'])]
class Shipment extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'delivery_proofs' => 'array',
        ];
    }

    /** Kurir yang ditugaskan (D-261). Data dari luar: hanya bentuk yang wajar disimpan; nilai kosong tidak menimpa yang sudah ada. */
    public function setDriver(mixed $name, mixed $phone): void
    {
        $driver = self::cleanDriver($name, $phone);
        $this->driver_name = $driver['name'] ?? $this->driver_name;
        $this->driver_phone = $driver['phone'] ?? $this->driver_phone;

        if ($this->isDirty(['driver_name', 'driver_phone'])) {
            $this->save();
        }
    }

    /** @return array{name: ?string, phone: ?string} null untuk nilai yang bentuknya tidak wajar */
    public static function cleanDriver(mixed $name, mixed $phone): array
    {
        $name = is_string($name) ? mb_substr(trim(strip_tags($name)), 0, 100) : '';
        $phone = is_string($phone) ? str_replace([' ', '-'], '', $phone) : '';

        return ['name' => $name !== '' ? $name : null, 'phone' => preg_match('/^\+?[0-9]{8,19}$/', $phone) ? $phone : null];
    }

    /**
     * Data kurir yang boleh tampil: hanya saat paket sedang diantar ke penerima (D-261).
     *
     * @return array{name: ?string, phone: ?string}|null
     */
    public function visibleDriver(): ?array
    {
        return $this->status === 'dropping_off' && ($this->driver_name || $this->driver_phone) ? ['name' => $this->driver_name, 'phone' => $this->driver_phone] : null;
    }

    /** @return HasMany<ShipmentEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class);
    }
}
