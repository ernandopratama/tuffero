<?php

namespace App\Policies;

use App\Models\StudioVideo;
use App\Models\User;
use App\Services\StudioAccess;

/** Akses per Studio Video (D-183), dipakai rute lewat `can:view|update|delete,studio`. Aturannya di StudioAccess. */
class StudioVideoPolicy
{
    public function __construct(private StudioAccess $access) {}

    public function view(User $user, StudioVideo $studio): bool
    {
        return $this->access->can($user, $studio, 'view');
    }

    /** Ubah isian, bahan, buat video, revisi, setujui, batal, caption. */
    public function update(User $user, StudioVideo $studio): bool
    {
        return $this->access->can($user, $studio, 'edit');
    }

    /** Hapus video dan mengatur bagikan: hanya pembuat atau Super Admin. */
    public function delete(User $user, StudioVideo $studio): bool
    {
        return $this->access->can($user, $studio, 'owner');
    }
}
