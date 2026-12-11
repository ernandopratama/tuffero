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
 *
 * D-210: video brand (ruang `tuffero` dengan `brand`) adalah video tim. Pemegang `studio.brand` (Marketing) dan `studio.approve`
 * (Pemilik, Admin Toko) mendapat `edit`; render final hanya oleh `studio.approve` (canApprove). Marketing tidak melihat video bebas.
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
        if ($studio->needsApproval() && $this->seesBrandVideos($user)) {
            return 'edit';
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

    /** Pemegang `studio.brand` atau `studio.approve` melihat semua video brand (D-210). */
    public function seesBrandVideos(User $user): bool
    {
        return $this->seesTuffero($user) && ($user->can('studio.brand') || $user->can('studio.approve'));
    }

    /** Render final video brand hanya oleh penyetuju; video bebas oleh siapa pun yang punya hak edit. */
    public function canApprove(User $user, StudioVideo $studio): bool
    {
        if (! $this->can($user, $studio, 'edit')) {
            return false;
        }

        return ! $studio->needsApproval() || $this->isSuperAdmin($user) || $user->can('studio.approve');
    }

    /** Akun yang hanya boleh membuat video brand (Marketing tanpa `studio.manage`): brand wajib dipilih. */
    public function mustUseBrand(User $user): bool
    {
        return ! $user->can('studio.manage') && $user->can('studio.brand');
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
        $brand = $this->seesBrandVideos($user);

        return $query->where(function (Builder $q) use ($user, $shares, $tuffero, $akc, $brand) {
            $q->whereRaw('1 = 0');
            if ($tuffero) {
                $q->orWhere(fn (Builder $t) => $t->where('workspace', StudioVideo::TUFFERO)->where(fn (Builder $own) => $own->where('created_by_user_id', $user->id)
                    ->orWhereIn('id', $shares->whereNotNull('studio_video_id')->pluck('studio_video_id'))
                    ->orWhereIn('created_by_user_id', $shares->whereNull('studio_video_id')->pluck('owner_user_id'))));
            }
            if ($brand) {
                $q->orWhere(fn (Builder $b) => $b->where('workspace', StudioVideo::TUFFERO)->whereNotNull('brand'));
            }
            if ($akc) {
                $q->orWhere('workspace', StudioVideo::AKC);
            }
        });
    }

    /** Boleh membuka halaman Studio Video: bisa membuat video, tim AKC, atau pernah menerima bagikan video Tuffero. */
    public function canOpen(User $user): bool
    {
        return $user->can('studio.manage') || $user->can('akc.view') || $this->seesBrandVideos($user) || ($this->seesTuffero($user) && $this->received($user)->isNotEmpty());
    }

    /**
     * Ruang kerja tempat akun ini boleh membuat video: Tuffero (`studio.manage`, atau `studio.brand` untuk video brand) dan/atau AKC (`akc.manage`).
     *
     * @return list<string>
     */
    public function creatableWorkspaces(User $user): array
    {
        return array_values(array_filter([
            ($user->can('studio.manage') || $user->can('studio.brand')) && $this->seesTuffero($user) ? StudioVideo::TUFFERO : null,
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
