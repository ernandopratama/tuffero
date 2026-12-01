<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Satu kunjungan halaman toko atau peristiwa corong (D-184). Tanpa IP dan tanpa cookie; `visitor` adalah hash harian.
 *
 * @property string $visitor
 * @property int|null $user_id
 * @property string $type
 * @property string|null $kind
 * @property string|null $path
 * @property string|null $ref
 * @property int|null $order_id
 * @property int $status
 * @property string|null $source
 * @property string|null $referrer_host
 * @property string|null $utm_source
 * @property string|null $utm_campaign
 * @property string|null $device
 * @property string|null $locale
 * @property Carbon $created_at
 */
class SiteVisit extends Model
{
    public const KEEP_DAYS = 90;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
