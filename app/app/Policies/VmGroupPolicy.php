<?php

namespace App\Policies;

use App\Enums\GroupRole;
use App\Models\User;
use App\Models\VmGroup;

class VmGroupPolicy
{
    public function before(User $user): ?bool
    {
        return $user->hasPermission('*') ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasPermission('vm_groups.view_any');
    }

    public function view(User $user, VmGroup $vmGroup): bool
    {
        return $vmGroup->members->contains($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('vm_groups.create');
    }

    public function update(User $user, VmGroup $vmGroup): bool
    {
        if (! $user->hasPermission('vm_groups.update')) {
            return false;
        }

        return $vmGroup->roleFor($user) === GroupRole::Owner->value;
    }

    public function manageMembers(User $user, VmGroup $vmGroup): bool
    {
        return $this->update($user, $vmGroup);
    }
}
