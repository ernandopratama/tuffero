<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Impersonation;
use App\Support\PermissionCatalog;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ImpersonationController extends Controller
{
    use ApiResponse;

    public function start(Request $request, User $user): JsonResponse
    {
        $admin = $request->user();
        abort_unless($admin->hasRole(PermissionCatalog::SUPER_ADMIN) && $request->hasSession(), 403);

        if (! $user->is_active || $user->roles()->doesntExist() || $user->hasRole(PermissionCatalog::SUPER_ADMIN)) {
            return $this->error('Hanya bisa masuk sebagai staf aktif selain Super Admin.', [], 422);
        }

        Impersonation::start($request, $admin, $user);

        return $this->success('Impersonation started.', ['user' => $user->accessProfile()]);
    }

    public function stop(Request $request): JsonResponse
    {
        $admin = User::find(Impersonation::id($request));
        abort_unless($admin?->is_active && $admin->hasRole(PermissionCatalog::SUPER_ADMIN), 403);

        Impersonation::stop($request, $admin);

        return $this->success('Impersonation stopped.', ['user' => $admin->accessProfile()]);
    }
}
