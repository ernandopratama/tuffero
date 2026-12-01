<?php

namespace App\Services;

use App\Models\StudioVideo;
use App\Models\StudioVideoShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Siapa boleh apa di Studio Video (D-183). Level per video:
 * - `owner`: pembuat video, atau Super Admin (melihat semua untuk pengawasan). Boleh semua, termasuk hapus dan bagikan.
 * - `edit`: dibagikan dengan hak edit. Semua kecuali hapus dan mengatur bagikan.
 * - `view`: dibagikan hanya untuk melihat hasil.
 * - null: tidak terlihat sama sekali.
 */
class StudioAccess
{
    /** @var array<int, Collection<int, StudioVideoShare>> bagikan yang diterima, per user (sekali query per permintaan) */
    private array $received = [];

    private ?int $requestId = null;

    public function isSuperAdmin(User $user): bool
    {
        return $user->hasRole('super-admin');
    }

    public function level(User $user, StudioVideo $studio): ?string
    {
        if ($this->isSuperAdmin($user) || (int) $studio->created_by_user_id === (int) $user->id) {
            return 'owner';
        }
        $shares = $this->received($user)->filter(fn (StudioVideoShare $s) => (int) $s->owner_user_id === (int) $studio->created_by_user_id
            && ($s->studio_video_id === null || (int) $s->studio_video_id === (int) $studio->id));

        return $shares->isEmpty() ? null : ($shares->contains('can_edit', true) ? 'edit' : 'view');
    }

    public function can(User $user, StudioVideo $studio, string $need): bool
    {
        $rank = ['view' => 1, 'edit' => 2, 'owner' => 3];

        return ($rank[$this->level($user, $studio)] ?? 0) >= $rank[$need];
    }

    /**
     * Video yang terlihat: semua untuk Super Admin; selain itu milik sendiri + yang dibagikan.
     *
     * @return Builder<StudioVideo>
     */
    public function visible(User $user): Builder
    {
        $query = StudioVideo::query();
        if ($this->isSuperAdmin($user)) {
            return $query;
        }
        $shares = $this->received($user);

        return $query->where(function (Builder $q) use ($user, $shares) {
            $q->where('created_by_user_id', $user->id)
                ->orWhereIn('id', $shares->whereNotNull('studio_video_id')->pluck('studio_video_id'))
                ->orWhereIn('created_by_user_id', $shares->whereNull('studio_video_id')->pluck('owner_user_id'));
        });
    }

    /** Boleh membuka halaman Studio Video: bisa membuat video, atau pernah menerima bagikan. */
    public function canOpen(User $user): bool
    {
        return $user->can('studio.manage') || $this->received($user)->isNotEmpty();
    }

    /** @return Collection<int, StudioVideoShare> */
    private function received(User $user): Collection
    {
        // Cache hanya untuk satu permintaan HTTP: instance ini bisa hidup lebih lama (tes, worker), bagikan bisa berubah.
        if ($this->requestId !== spl_object_id(request())) {
            $this->received = [];
            $this->requestId = spl_object_id(request());
        }

        return $this->received[$user->id] ??= StudioVideoShare::where('user_id', $user->id)->get();
    }
}
