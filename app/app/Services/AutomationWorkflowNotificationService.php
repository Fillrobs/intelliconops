<?php

namespace App\Services;

use App\Enums\GroupRole;
use App\Models\AutomationStepRun;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class AutomationWorkflowNotificationService
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function approvalRequired(AutomationStepRun $stepRun): void
    {
        $stepRun->loadMissing([
            'run.workflow',
            'run.starter',
            'run.virtualMachine.group.members',
            'versionStep',
            'provisioningJob',
        ]);
        $run = $stepRun->run;
        $virtualMachine = $stepRun->nodeVm ?? $run->virtualMachine;
        if (! $virtualMachine || ! $stepRun->provisioningJob) {
            return;
        }

        $permissionApprovers = User::query()
            ->with(['role', 'rbacGroups.role', 'activeElevations.requestedRole'])
            ->where('active', true)
            ->get()
            ->filter(fn (User $user) => $this->canDecide($user, $stepRun));
        $owners = $virtualMachine->group->members()
            ->where('users.active', true)
            ->wherePivot('role', GroupRole::Owner->value)
            ->get();
        $recipients = $permissionApprovers
            ->merge($owners)
            ->filter(fn (User $user) => $this->canDecide($user, $stepRun))
            ->unique('id')
            ->values();
        if ($recipients->isEmpty()) {
            return;
        }

        $stepNumber = $stepRun->sequence + 1;
        $context = $this->context($stepRun) + [
            'requester' => $run->starter?->name,
            'action' => 'workflow approval',
        ];
        $this->notifications->dispatch(
            'approval.required',
            $recipients,
            "Workflow approval required: {$run->workflow->label} step {$stepNumber}",
            "{$run->starter?->name} started Workflow run #{$run->id}. Step {$stepNumber}, '{$stepRun->versionStep->name}', is waiting for approval against '{$virtualMachine->name}'.",
            $context,
            route('workflows.runs.show', $run),
        );
    }

    public function approvalResolved(
        AutomationStepRun $stepRun,
        User $decisionMaker,
        string $decision,
        ?string $reason = null,
    ): void {
        $stepRun->loadMissing(['run.workflow', 'run.starter', 'run.virtualMachine', 'versionStep']);
        $run = $stepRun->run;
        $starter = $run->starter;
        if (! $starter || $starter->is($decisionMaker)) {
            return;
        }

        $stepNumber = $stepRun->sequence + 1;
        $approved = $decision === 'approved';
        $waitingRelease = $stepRun->provisioningJob?->status === \App\Enums\JobStatus::PendingRelease;
        $body = $approved
            ? "{$decisionMaker->name} approved step {$stepNumber}, '{$stepRun->versionStep->name}'. ".($waitingRelease ? 'Awaiting operator release.' : 'Execution has resumed.')
            : "{$decisionMaker->name} rejected step {$stepNumber}, '{$stepRun->versionStep->name}'. Reason: {$reason}";
        $this->notifications->dispatch(
            $approved ? 'workflow.approval.approved' : 'workflow.approval.rejected',
            [$starter],
            "Workflow run #{$run->id} step {$decision}",
            $body,
            $this->context($stepRun) + ['decision_by' => $decisionMaker->name, 'reason' => $reason],
            route('workflows.runs.show', $run),
        );
    }

    public function canDecide(User $user, AutomationStepRun $stepRun): bool
    {
        $stepRun->loadMissing(['run.virtualMachine.group.members', 'nodeVm.group.members', 'provisioningJob']);
        $virtualMachine = $stepRun->nodeVm ?? $stepRun->run?->virtualMachine;
        $release = app(BlueprintExecutionReleaseService::class);
        if ($stepRun->provisioningJob && $release->governed($stepRun->provisioningJob)) {
            return $release->canOperationalDecide($stepRun->provisioningJob, $user, 'jobs.approve');
        }
        if (! $virtualMachine || ! Gate::forUser($user)->allows('view', $virtualMachine)) {
            return false;
        }

        return $user->hasPermission('jobs.approve')
            || $virtualMachine->group->roleFor($user) === GroupRole::Owner->value;
    }

    private function context(AutomationStepRun $stepRun): array
    {
        return [
            'automation_run_id' => $stepRun->automation_run_id,
            'automation_step_run_id' => $stepRun->id,
            'job_id' => $stepRun->provisioning_job_id,
            'workflow' => $stepRun->run->workflow->label,
            'workflow_step' => $stepRun->versionStep->name,
            'vm_id' => $stepRun->node_vm_id ?? $stepRun->run->virtual_machine_id,
            'vm_name' => ($stepRun->nodeVm ?? $stepRun->run->virtualMachine)?->name,
        ];
    }
}
