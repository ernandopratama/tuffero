<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read Product|null $product Produk yang sudah dihapus (soft delete) tidak ikut dimuat.
 */
#[Fillable(['product_id', 'order_item_id', 'author_name', 'rating', 'body', 'is_published', 'is_auto'])]
class ProductReview extends Model
{
    use HasPublicId;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['rating' => 'integer', 'is_published' => 'boolean', 'is_auto' => 'boolean'];
    }

    /** @return HasMany<ProductReviewPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ProductReviewPhoto::class)->orderBy('position');
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
