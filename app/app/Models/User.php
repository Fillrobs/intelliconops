<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role_id', 'can_use_break_glass', 'is_elevation_approver', 'active', 'oidc_provider', 'oidc_id', 'oidc_groups'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'can_use_break_glass' => 'boolean',
            'is_elevation_approver' => 'boolean',
            'oidc_groups' => 'array',
            'active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function vmGroups()
    {
        return $this->belongsToMany(VmGroup::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    public function ownedVirtualMachines()
    {
        return $this->hasMany(VirtualMachine::class, 'owner_user_id');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }

    public function unreadNotifications()
    {
        return $this->hasMany(Notification::class)->whereNull('read_at');
    }

    public function notificationPreferences()
    {
        return $this->hasMany(UserNotificationPreference::class);
    }

    public function apiTokens()
    {
        return $this->hasMany(ApiToken::class);
    }

    public function rbacGroups()
    {
        return $this->belongsToMany(RbacGroup::class)->withTimestamps();
    }

    public function elevationRequests()
    {
        return $this->hasMany(PermissionElevation::class, 'requester_user_id');
    }

    public function activeElevations()
    {
        return $this->elevationRequests()
            ->where('status', PermissionElevation::STATUS_APPROVED)
            ->where('expires_at', '>', now());
    }

    public function elevationApprovals()
    {
        return $this->hasMany(PermissionElevation::class, 'approved_by_user_id');
    }

    public function isAdministrator(): bool
    {
        return $this->hasPermission('*');
    }

    /**
     * Check whether the user has a specific granular permission.
     *
     * Resolves from the user's direct role, direct RBAC groups, and active
     * parent groups. The special '*' permission grants everything.
     */
    public function hasPermission(string $permission): bool
    {
        $permissions = $this->effectivePermissions();

        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }

    /** @return array<string> */
    public function effectivePermissions(): array
    {
        return $this->permissionResolution()['effective_permissions'];
    }

    /**
     * Resolve effective permissions and retain every source for audit output.
     *
     * @return array{effective_permissions: array<string>, sources: array<int, array<string, mixed>>, permission_sources: array<string, array<string>>}
     */
    public function permissionResolution(): array
    {
        $this->loadMissing(['role', 'rbacGroups.role']);
        $sources = [];

        if ($this->role) {
            $sources[] = [
                'type' => 'direct_role',
                'role_id' => $this->role->id,
                'role' => $this->role->name,
                'label' => $this->role->label,
                'permissions' => $this->role->permissions ?? [],
            ];
        }

        foreach ($this->effectiveRbacGroupSources() as $groupSource) {
            $group = $groupSource['group'];

            if (! $group->role) {
                continue;
            }

            $sources[] = [
                'type' => $groupSource['depth'] === 0 ? 'direct_group' : 'parent_group',
                'group_id' => $group->id,
                'group' => $group->slug,
                'group_name' => $group->name,
                'via_group_id' => $groupSource['via_group_id'],
                'depth' => $groupSource['depth'],
                'role_id' => $group->role->id,
                'role' => $group->role->name,
                'label' => $group->role->label,
                'permissions' => $group->role->permissions ?? [],
            ];
        }

        $this->loadMissing('activeElevations.requestedRole');
        foreach ($this->activeElevations as $elevation) {
            $sources[] = [
                'type' => 'jit_elevation',
                'elevation_id' => $elevation->id,
                'role_id' => $elevation->requested_role_id,
                'role' => $elevation->requestedRole?->name,
                'label' => $elevation->requestedRole?->label ?? 'Temporary elevation',
                'permissions' => $elevation->permissions_snapshot ?? [],
                'approved_by_user_id' => $elevation->approved_by_user_id,
                'expires_at' => $elevation->expires_at?->toIso8601String(),
            ];
        }

        $permissionSources = [];

        foreach ($sources as $source) {
            $sourceLabel = match ($source['type']) {
                'direct_role' => "Direct role: {$source['label']}",
                'direct_group' => "Group: {$source['group_name']} ({$source['label']})",
                'parent_group' => "Parent group: {$source['group_name']} ({$source['label']})",
                'jit_elevation' => "JIT elevation #{$source['elevation_id']}: {$source['label']} (expires {$source['expires_at']})",
            };

            foreach ($source['permissions'] as $permission) {
                $permissionSources[$permission] ??= [];
                if (! in_array($sourceLabel, $permissionSources[$permission], true)) {
                    $permissionSources[$permission][] = $sourceLabel;
                }
            }
        }

        $effective = array_keys($permissionSources);
        sort($effective);
        ksort($permissionSources);

        return [
            'effective_permissions' => $effective,
            'sources' => $sources,
            'permission_sources' => $permissionSources,
        ];
    }

    /**
     * Get the IDs of VM groups this user can see, considering
     * both direct membership and RBAC group scoping.
     */
    public function visibleVmGroupIds(): ?array
    {
        // Any effective administrator grant sees everything.
        if ($this->hasPermission('*')) {
            return null;
        }

        // Collect VM group IDs from direct and inherited RBAC group scoping.
        $ids = [];

        foreach ($this->effectiveRbacGroupSources() as $groupSource) {
            $group = $groupSource['group'];
            $scoped = $group->visibleVmGroupIds();
            if ($scoped === null) {
                return null; // at least one unscoped group → see all
            }
            $ids = array_merge($ids, $scoped);
        }

        // Also include VM groups the user is directly a member of
        $directIds = $this->vmGroups()->pluck('vm_groups.id')->toArray();
        $ids = array_merge($ids, $directIds);

        return empty($ids) ? [] : array_unique($ids);
    }

    /** @return array<int> */
    public function effectiveRbacGroupIds(): array
    {
        return collect($this->effectiveRbacGroupSources())
            ->pluck('group.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Check whether the user has any of the given permissions.
     */
    public function hasAnyPermission(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Active direct RBAC groups and their active ancestors. An inactive group
     * cuts off that inheritance branch.
     *
     * @return array<int, array{group: RbacGroup, via_group_id: int, depth: int}>
     */
    private function effectiveRbacGroupSources(): array
    {
        $this->loadMissing('rbacGroups.role');
        $resolved = [];

        foreach ($this->rbacGroups as $directGroup) {
            if (! $directGroup->is_active) {
                continue;
            }

            $current = $directGroup;
            $depth = 0;
            $branchVisited = [];

            while ($current && $current->is_active && ! isset($branchVisited[$current->id])) {
                $branchVisited[$current->id] = true;
                $key = $current->id;

                if (! isset($resolved[$key]) || $depth < $resolved[$key]['depth']) {
                    $current->loadMissing('role');
                    $resolved[$key] = [
                        'group' => $current,
                        'via_group_id' => $directGroup->id,
                        'depth' => $depth,
                    ];
                }

                if (! $current->parent_id) {
                    break;
                }

                $current->loadMissing('parent.role');
                $current = $current->parent;
                $depth++;
            }
        }

        return array_values($resolved);
    }
}
