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

    /** @return HasMany<ShipmentEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class);
    }
}
