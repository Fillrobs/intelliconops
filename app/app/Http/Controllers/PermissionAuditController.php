<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\PermissionRegistry;

class PermissionAuditController extends Controller
{
    public function __construct()
    {
        abort_unless(request()->user()?->hasPermission('*') ?? false, 403);
    }

    public function show(User $user)
    {
        $resolution = $user->permissionResolution();
        $knownPermissions = array_keys(PermissionRegistry::all(includeWildcard: false));
        $directPermissions = $this->permissionsForSources($resolution['sources'], ['direct_role']);
        $groupPermissions = $this->permissionsForSources($resolution['sources'], ['direct_group', 'parent_group']);
        $elevationPermissions = $this->permissionsForSources($resolution['sources'], ['jit_elevation']);
        $effectivePermissions = $this->expandWildcard($resolution['effective_permissions'], $knownPermissions);
        $expandedDirect = $this->expandWildcard($directPermissions, $knownPermissions);
        $expandedGroups = $this->expandWildcard($groupPermissions, $knownPermissions);
        $expandedElevations = $this->expandWildcard($elevationPermissions, $knownPermissions);
        $registeredWithLabels = PermissionRegistry::all(includeWildcard: false);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'grants_all' => in_array('*', $resolution['effective_permissions'], true),
            'effective_permissions' => $effectivePermissions,
            'permission_sources' => $resolution['permission_sources'],
            'sources' => $resolution['sources'],
            'diff' => [
                'granted_by_groups' => array_values(array_diff($expandedGroups, $expandedDirect)),
                'granted_by_elevations' => array_values(array_diff($expandedElevations, array_unique([...$expandedDirect, ...$expandedGroups]))),
                'direct_role_only' => array_values(array_diff($expandedDirect, $expandedGroups)),
                'not_granted' => array_values(array_diff($knownPermissions, $effectivePermissions)),
                'unknown_permissions' => array_values(array_diff(
                    array_filter($resolution['effective_permissions'], fn (string $permission) => $permission !== '*'),
                    $knownPermissions,
                )),
            ],
            'registry' => $registeredWithLabels,
        ]);
    }

    /** @param array<int, array<string, mixed>> $sources */
    private function permissionsForSources(array $sources, array $types): array
    {
        $permissions = [];

        foreach ($sources as $source) {
            if (in_array($source['type'], $types, true)) {
                $permissions = [...$permissions, ...$source['permissions']];
            }
        }

        return array_values(array_unique($permissions));
    }

    /** @param array<string> $permissions @param array<string> $knownPermissions */
    private function expandWildcard(array $permissions, array $knownPermissions): array
    {
        if (in_array('*', $permissions, true)) {
            return $knownPermissions;
        }

        $permissions = array_values(array_unique(array_filter(
            $permissions,
            fn (string $permission) => $permission !== '*',
        )));
        sort($permissions);

        return $permissions;
    }
}
