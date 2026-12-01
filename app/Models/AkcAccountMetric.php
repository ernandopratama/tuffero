<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Performa akun @alurkisahcerita per periode (D-188), diisi manual dari Insights Instagram.
 *
 * @property CarbonInterface $period_end
 */
#[Fillable(['period_days', 'period_end', 'followers_total', 'followers_gained', 'views', 'accounts_reached', 'accounts_engaged', 'interactions', 'profile_visits'])]
class AkcAccountMetric extends Model
{
    use HasPublicId;

    public const PERIODS = [1, 7, 30];

    public const NUMBERS = ['followers_total', 'followers_gained', 'views', 'accounts_reached', 'accounts_engaged', 'interactions', 'profile_visits'];

    protected function casts(): array
    {
        return ['period_end' => 'date'];
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
