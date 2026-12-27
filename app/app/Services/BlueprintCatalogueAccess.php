<?php

namespace App\Services;

use App\Models\Blueprint;
use App\Models\BlueprintGroupAccess;
use App\Models\BlueprintVersion;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class BlueprintCatalogueAccess
{
    public function canConsume(Blueprint $blueprint, VmGroup $group, User $user): bool
    {
        $version = $blueprint->requestableVersion();

        return $version !== null && $this->canConsumeVersion($version, $group, $user);
    }

    public function canConsumeVersion(BlueprintVersion $version, VmGroup $group, User $user): bool
    {
        $blueprint = $version->blueprint;
        if (! $version->isExecutionEligible()
            || ! $group->cloudAccount?->enabled
            || $group->cloudAccount->provider !== ($version->source_bundle['spec']['provider'] ?? $blueprint->provider)
            || ! $user->hasPermission('virtual_machines.create')) {
            return false;
        }

        return $this->allowsGroup($blueprint, $group, $user);
    }

    /** Authorise a pinned, independently reviewed version against an existing VM. */
    public function canTarget(BlueprintVersion $version, VirtualMachine $vm, User $user): bool
    {
        $group = $vm->group;

        return $user->active && $group && $version->blueprint && $version->status === 'published'
            && $version->blueprint->status !== 'retired' && $version->approvedReview?->status === 'approved'
            && $vm->cloudAccount?->enabled && (int) $group->cloudAccount?->id === (int) $vm->cloud_account_id
            && data_get($version->source_bundle, 'spec.provider') === $vm->provider
            && Gate::forUser($user)->allows('manage', $vm)
            && $this->allowsGroup($version->blueprint, $group, $user);
    }

    private function allowsGroup(Blueprint $blueprint, VmGroup $group, User $user): bool
    {
        // Query current catalogue and membership state at the decision boundary.
        $access = BlueprintGroupAccess::query()->where('blueprint_id', $blueprint->id)
            ->where('vm_group_id', $group->id)->first();
        if (! $access) {
            return false;
        }

        if ($user->isAdministrator()) {
            return true;
        }

        $role = $group->members()->whereKey($user->id)->first()?->pivot?->role;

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
