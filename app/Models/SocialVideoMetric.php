<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Angka satu video akun pada satu hari, dari API resmi (D-254). Diisi `social:sync`, tidak diubah manual.
 *
 * @property int $id
 * @property string $platform
 * @property string $video_id
 * @property string|null $title
 * @property string|null $share_url
 * @property Carbon|null $posted_at
 * @property Carbon $measured_on
 * @property int $views
 * @property int $likes
 * @property int $comments
 * @property int $shares
 */
class SocialVideoMetric extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'posted_at' => 'datetime',
            'measured_on' => 'date',
            'views' => 'integer',
            'likes' => 'integer',
            'comments' => 'integer',
            'shares' => 'integer',
        ];
    }
}
