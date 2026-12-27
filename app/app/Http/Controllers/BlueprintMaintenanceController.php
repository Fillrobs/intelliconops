<?php

namespace App\Http\Controllers;

use App\Models\VirtualMachine;
use App\Services\BlueprintMaintenanceService;
use Illuminate\Http\Request;

class BlueprintMaintenanceController extends Controller
{
    public function __invoke(
        Request $request,
        VirtualMachine $virtualMachine,
        string $action,
        BlueprintMaintenanceService $maintenance,
    ) {
        $virtualMachine->load(['group.members', 'blueprint']);
        $this->authorize('manage', $virtualMachine);

        [$job, $created] = $maintenance->queue($virtualMachine, $action, $request->user());

        return redirect()->route('jobs.show', $job)->with(
            $created ? 'success' : 'info',
            $created ? match ($job->status) {
                \App\Enums\JobStatus::PendingApproval => 'Blueprint maintenance action awaiting approval.',
                \App\Enums\JobStatus::PendingRelease => 'Blueprint maintenance action awaiting operator release.',
                default => 'Blueprint maintenance action queued.',
            } : 'This maintenance action is already in progress.'
        );
    }
}
