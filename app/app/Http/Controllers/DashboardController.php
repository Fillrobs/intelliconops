<?php

namespace App\Http\Controllers;

use App\Enums\JobStatus;
use App\Models\ProvisioningJob;
use App\Models\VirtualMachine;
use App\Models\VmGroup;

class DashboardController extends Controller
{
    public function __invoke()
    {
        $user = request()->user();
        $groupIds = $user->isAdministrator()
            ? VmGroup::query()->pluck('id')
            : $user->vmGroups()->pluck('vm_groups.id');

        $vms = VirtualMachine::query()->whereIn('vm_group_id', $groupIds);
        $jobs = ProvisioningJob::query()->whereHas('virtualMachine', fn ($q) => $q->whereIn('vm_group_id', $groupIds));

        return view('dashboard', [
            'vmCount' => (clone $vms)->count(),
            'runningCount' => (clone $vms)->whereIn('status', ['running', 'provisioning'])->count(),
            'groupCount' => $groupIds->count(),
            'pendingCount' => (clone $jobs)->where('status', JobStatus::PendingApproval)->count(),
            'recentJobs' => $jobs->with(['virtualMachine', 'requester'])->latest()->limit(8)->get(),
        ]);
    }
}
