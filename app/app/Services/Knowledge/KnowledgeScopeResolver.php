<?php

namespace App\Services\Knowledge;

use App\Models\RbacGroup;
use App\Models\User;

class KnowledgeScopeResolver
{
    /** @return array<int> */
    public function overlayGroupIds(User $user, ?int $rbacGroupId, ?int $targetVmGroupId): array
    {
        $effectiveGroupIds = $user->effectiveRbacGroupIds();
        if ($rbacGroupId !== null) {
            $allowed = $user->hasPermission('*') || in_array($rbacGroupId, $effectiveGroupIds, true);
            if (! $allowed || ! $this->targetIsVisibleTo($user, $targetVmGroupId)) {
                return [];
            }

            return RbacGroup::query()
                ->whereKey($rbacGroupId)
                ->where('is_active', true)
                ->when($targetVmGroupId !== null, fn ($query) => $query->where(function ($scope) use ($targetVmGroupId): void {
                    $scope->whereDoesntHave('vmGroups')
                        ->orWhereHas('vmGroups', fn ($vmGroups) => $vmGroups->whereKey($targetVmGroupId));
                }))
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
        }

        // An administrator must name an overlay explicitly. A target VM group
        // alone never mixes every matching private corpus into an admin prompt.
        if ($targetVmGroupId === null || $user->hasPermission('*') || $effectiveGroupIds === []) {
            return [];
        }
        if (! $this->targetIsVisibleTo($user, $targetVmGroupId)) {
            return [];
        }

        return RbacGroup::query()
            ->whereIn('id', $effectiveGroupIds)
            ->where('is_active', true)
            ->where(function ($scope) use ($targetVmGroupId): void {
                $scope->whereDoesntHave('vmGroups')
                    ->orWhereHas('vmGroups', fn ($vmGroups) => $vmGroups->whereKey($targetVmGroupId));
            })
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function targetIsVisibleTo(User $user, ?int $targetVmGroupId): bool
    {
        if ($targetVmGroupId === null) {
            return true;
        }

        $visibleIds = $user->visibleVmGroupIds();

        return $visibleIds === null || in_array($targetVmGroupId, $visibleIds, true);
    }

    /**
     * Mandatory overlay policy follows the target VM group, not the optional
     * prompt-retrieval selection. An administrator cannot bypass a policy that
     * is explicitly attached to the execution target by omitting an overlay.
     *
     * @return array<int>
     */
    public function policyOverlayGroupIds(User $user, int $targetVmGroupId): array
    {
        if (! $this->targetIsVisibleTo($user, $targetVmGroupId)) {
            return [];
        }

        $query = RbacGroup::query()
            ->where('is_active', true)
            ->whereHas('vmGroups', fn ($vmGroups) => $vmGroups->whereKey($targetVmGroupId));

        if (! $user->hasPermission('*')) {
            $effectiveGroupIds = $user->effectiveRbacGroupIds();
            if ($effectiveGroupIds === []) {
                return [];
            }
            $query->whereIn('id', $effectiveGroupIds);
        }

        return $query->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }
}
