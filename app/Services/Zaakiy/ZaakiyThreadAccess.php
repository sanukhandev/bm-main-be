<?php

namespace App\Services\Zaakiy;

use App\Models\User;
use App\Models\ZaakiyThread;
use Illuminate\Support\Facades\DB;

final class ZaakiyThreadAccess
{
    /** @return array<int, string> */
    public function permissions(User $user, int $branchId): array
    {
        if (! $user->isActive()) {
            return [];
        }
        if ($user->isSuperAdmin()) {
            return ['*'];
        }
        if (! $user->belongsToBranch($branchId) || ! DB::table('branches')->where('id', $branchId)->where('status', 'active')->exists()) {
            return [];
        }

        $roles = DB::table('user_global_roles')->where('user_id', $user->id)->pluck('role_id')
            ->merge(DB::table('branch_user_roles')->where('user_id', $user->id)->where('branch_id', $branchId)->pluck('role_id'))
            ->unique();

        return DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->whereIn('role_permissions.role_id', $roles)
            ->distinct()->pluck('permissions.key')->sort()->values()->all();
    }

    /** @param array<int, string> $current */
    public function canRead(ZaakiyThread $thread, array $current): bool
    {
        if (in_array('*', $current, true)) {
            return true;
        }

        // Legacy threads have no reliable record of the permissions used to create them.
        $required = $thread->access_permissions
            ?? DB::table('permissions')->pluck('key')->all();

        return ! in_array('*', $required, true) && array_diff($required, $current) === [];
    }
}
