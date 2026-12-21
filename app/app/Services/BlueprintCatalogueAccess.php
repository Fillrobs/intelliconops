<?php

namespace App\Services;

use App\Models\Blueprint;
use App\Models\BlueprintGroupAccess;
use App\Models\User;
use App\Models\VmGroup;
use Illuminate\Support\Collection;

class BlueprintCatalogueAccess
{
    public function canConsume(Blueprint $blueprint, VmGroup $group, User $user): bool
    {
        if (! $blueprint->isRequestable()
            || ! $group->cloudAccount?->enabled
            || $group->cloudAccount->provider !== $blueprint->provider
            || ! $user->hasPermission('virtual_machines.create')) {
            return false;
        }

        $access = $blueprint->groupAccesses
            ->firstWhere('vm_group_id', $group->id)
            ?? BlueprintGroupAccess::query()
                ->where('blueprint_id', $blueprint->id)
                ->where('vm_group_id', $group->id)
                ->first();
        if (! $access) {
            return false;
        }

        if ($user->isAdministrator()) {
            return true;
        }

        $role = $group->roleFor($user)
            ?? $group->members()->whereKey($user->id)->value('vm_group_user.role');

        return $role !== null && in_array($role, $access->allowed_roles ?? [], true);
    }

    /** @return Collection<int, VmGroup> */
    public function eligibleGroups(Blueprint $blueprint, User $user): Collection
    {
        $blueprint->loadMissing('groupAccesses.group.cloudAccount');

        return $blueprint->groupAccesses
            ->map(fn (BlueprintGroupAccess $access) => $access->group)
            ->filter(fn (?VmGroup $group) => $group && $this->canConsume($blueprint, $group, $user))
            ->sortBy('name')
            ->values();
    }
}
