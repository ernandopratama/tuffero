<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use App\Services\SiteLock;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['name', 'name_en', 'slug', 'product_category_id', 'product_type_id', 'description', 'description_en', 'translation_mode', 'badges', 'is_published', 'team_only'])]
class Product extends Model
{
    use HasPublicId, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'team_only' => 'boolean',
            'badges' => 'array',
        ];
    }

    /**
     * Produk yang boleh dilihat dan dibeli pengunjung ini: tayang, dan bukan khusus tim kecuali ia masuk lewat /akses (D-305).
     *
     * @param  Builder<self>  $query
     */
    public function scopeForSale(Builder $query): void
    {
        $query->where('is_published', true)->when(! SiteLock::isTeam(request()), fn (Builder $inner) => $inner->where('team_only', false));
    }

    public function isForSale(): bool
    {
        return $this->is_published && (! $this->team_only || SiteLock::isTeam(request()));
    }

    /** @return BelongsTo<ProductCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    /** @return BelongsTo<ProductType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(ProductType::class, 'product_type_id');
    }

    /** @return HasMany<ProductVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /** @return HasMany<ProductImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order')->orderBy('id');
    }
}
