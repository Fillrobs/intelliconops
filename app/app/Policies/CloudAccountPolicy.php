<?php

namespace App\Policies;

use App\Models\CloudAccount;
use App\Models\User;

class CloudAccountPolicy
{
    public function before(User $user): ?bool
    {
        return $user->hasPermission('*') ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasPermission('cloud_accounts.view_any');
    }

    public function view(User $user, CloudAccount $cloudAccount): bool
    {
        return $user->hasPermission('cloud_accounts.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('cloud_accounts.create');
    }

    public function update(User $user, CloudAccount $cloudAccount): bool
    {
        return $user->hasPermission('cloud_accounts.update');
    }
}
