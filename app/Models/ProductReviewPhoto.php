<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['product_review_id', 'path', 'thumb_path', 'width', 'height', 'position'])]
class ProductReviewPhoto extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer', 'position' => 'integer'];
    }

    /** @return BelongsTo<ProductReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(ProductReview::class, 'product_review_id');
    }

    /** @return array{src: string, thumb: string, width: int, height: int} */
    public function present(): array
    {
        return ['src' => '/storage/'.$this->path, 'thumb' => '/storage/'.$this->thumb_path, 'width' => $this->width, 'height' => $this->height];
    }
}
