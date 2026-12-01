<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Salinan isi keranjang pelanggan yang sedang masuk (D-184), untuk daftar keranjang ditinggal. Keranjang tamu hanya di session.
 *
 * @property list<array{sku: string, name: string, quantity: int, price: int}> $items
 */
class CartSnapshot extends Model
{
    /** Tidak berubah selama ini dianggap ditinggal. */
    public const IDLE_MINUTES = 60;

    public const KEEP_DAYS = 90;

    protected $fillable = ['user_id', 'items', 'item_count', 'value'];

    protected function casts(): array
    {
        return ['items' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
