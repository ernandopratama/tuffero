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
 *
 * D-188: ruang kerja `akc` (Instagram @alurkisahcerita) tidak memakai bagikan. Pembuat atau Super Admin = `owner`, pemegang `akc.manage`
 * = `edit`, pemegang `akc.view` (Pemilik) = `view`. Akun yang hanya Admin AKC tidak pernah melihat video ruang `tuffero`, walau dibagikan.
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

    /** Akun yang hanya memegang role Admin AKC tidak boleh melihat data Tuffero (D-188). */
    public function seesTuffero(User $user): bool
    {
        return $user->getRoleNames()->diff(['admin-akc'])->isNotEmpty();
    }

    public function level(User $user, StudioVideo $studio): ?string
    {
        if ($this->isSuperAdmin($user)) {
            return 'owner';
        }
        if ($studio->workspace === StudioVideo::AKC) {
            if (! $user->can('akc.view')) {
                return null;
            }

            return (int) $studio->created_by_user_id === (int) $user->id ? 'owner' : ($user->can('akc.manage') ? 'edit' : 'view');
        }
        if (! $this->seesTuffero($user)) {
            return null;
        }
        if ((int) $studio->created_by_user_id === (int) $user->id) {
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
        $tuffero = $this->seesTuffero($user);
        $akc = $user->can('akc.view');

        return $query->where(function (Builder $q) use ($user, $shares, $tuffero, $akc) {
            $q->whereRaw('1 = 0');
            if ($tuffero) {
                $q->orWhere(fn (Builder $t) => $t->where('workspace', StudioVideo::TUFFERO)->where(fn (Builder $own) => $own->where('created_by_user_id', $user->id)
                    ->orWhereIn('id', $shares->whereNotNull('studio_video_id')->pluck('studio_video_id'))
                    ->orWhereIn('created_by_user_id', $shares->whereNull('studio_video_id')->pluck('owner_user_id'))));
            }
            if ($akc) {
                $q->orWhere('workspace', StudioVideo::AKC);
            }
        });
    }

    /** Boleh membuka halaman Studio Video: bisa membuat video, tim AKC, atau pernah menerima bagikan video Tuffero. */
    public function canOpen(User $user): bool
    {
        return $user->can('studio.manage') || $user->can('akc.view') || ($this->seesTuffero($user) && $this->received($user)->isNotEmpty());
    }

    /**
     * Ruang kerja tempat akun ini boleh membuat video: Tuffero (`studio.manage`) dan/atau AKC (`akc.manage`).
     *
     * @return list<string>
     */
    public function creatableWorkspaces(User $user): array
    {
        return array_values(array_filter([
            $user->can('studio.manage') && $this->seesTuffero($user) ? StudioVideo::TUFFERO : null,
            $user->can('akc.manage') ? StudioVideo::AKC : null,
        ]));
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
