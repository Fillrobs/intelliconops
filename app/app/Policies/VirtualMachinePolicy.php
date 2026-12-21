<?php

namespace App\Policies;

use App\Enums\GroupRole;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;

class VirtualMachinePolicy
{
    public function before(User $user): ?bool
    {
        return $user->hasPermission('*') ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasPermission('virtual_machines.view_any');
    }

    public function view(User $user, VirtualMachine $virtualMachine): bool
    {
        if (! $virtualMachine->group) {
            return false; // group-less (target-managed) VMs are admin-only
        }

        return $virtualMachine->group->members->contains($user);
    }

    public function create(User $user, ?VmGroup $group = null): bool
    {
        if (! $user->hasPermission('virtual_machines.create') || ! $group) {
            return false;
        }

        return in_array($group->roleFor($user), [
            GroupRole::Owner->value,
            GroupRole::Member->value,
        ], true);
    }

    public function manage(User $user, VirtualMachine $virtualMachine): bool
    {
        if (! $user->hasPermission('virtual_machines.manage')) {
            return false;
        }

        if (! $virtualMachine->group) {
            return false; // group-less (target-managed) VMs are admin-only
        }

        $groupRole = $virtualMachine->group->roleFor($user);

        return $groupRole === GroupRole::Owner->value
            || ($groupRole === GroupRole::Member->value && $virtualMachine->owner_user_id === $user->id);
    }

    public function delete(User $user, VirtualMachine $virtualMachine): bool
    {
        return $this->manage($user, $virtualMachine);
    }
}
