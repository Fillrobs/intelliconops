<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Validation\ValidationException;

class AdministratorGuard
{
    /**
     * Enforce the invariant that at least one active user retains effective
     * full-platform access after an access-control mutation.
     */
    public static function ensureActiveAdministratorRemains(): void
    {
        $hasAdministrator = User::query()
            ->where('active', true)
            ->with(['role', 'rbacGroups.role'])
            ->get()
            ->contains(function (User $user) {
                foreach ($user->permissionResolution()['sources'] as $source) {
                    if ($source['type'] !== 'jit_elevation' && in_array('*', $source['permissions'], true)) {
                        return true;
                    }
                }

                return false;
            });

        if (! $hasAdministrator) {
            throw ValidationException::withMessages([
                'administrator' => 'This change would remove the final active administrator.',
            ]);
        }
    }
}
