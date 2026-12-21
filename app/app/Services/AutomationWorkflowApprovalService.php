<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\AutomationRun;
use App\Models\AutomationStepRun;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AutomationWorkflowApprovalService
{
    public function __construct(
        private readonly AutomationWorkflowRunner $runner,
        private readonly AutomationWorkflowNotificationService $notifications,
    ) {}

    public function canDecide(User $user, AutomationStepRun $stepRun): bool
    {
        return $this->notifications->canDecide($user, $stepRun)
            && $stepRun->status === AutomationStepRun::WAITING_APPROVAL
            && $stepRun->provisioningJob?->status === JobStatus::PendingApproval;
    }

    public function approve(AutomationStepRun $stepRun, User $user): AutomationRun
    {
        $this->authorizeDecision($stepRun, $user);

        $jobId = DB::transaction(function () use ($stepRun, $user): int {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $job = $lockedStep->provisioningJob()->lockForUpdate()->firstOrFail();
            $this->ensurePending($lockedStep, $job->status);
            $job->update([
                'status' => JobStatus::Queued,
                'approved_by' => $user->id,
                'approved_at' => now(),
                'error' => null,
            ]);
            $job->events()->create([
                'phase' => 'workflow_approval',
                'message' => "Workflow step approved by {$user->name}.",
                'progress' => 10,
                'context' => [
                    'automation_run_id' => $lockedStep->automation_run_id,
                    'automation_step_run_id' => $lockedStep->id,
                ],
                'created_at' => now(),
            ]);
            Audit::record('automation_workflow.step_approved', $lockedStep, null, [
                'automation_run_id' => $lockedStep->automation_run_id,
                'provisioning_job_id' => $job->id,
                'approved_by' => $user->id,
            ]);

            return $job->id;
        });

        $run = $this->runner->advanceForJob($jobId)?->fresh() ?? $stepRun->run->fresh();
        $this->notifyResolved($stepRun, $user, 'approved');

        return $run;
    }

    public function reject(AutomationStepRun $stepRun, User $user, string $reason): AutomationRun
    {
        $this->authorizeDecision($stepRun, $user);
        $reason = trim($reason);

        $jobId = DB::transaction(function () use ($stepRun, $user, $reason): int {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $job = $lockedStep->provisioningJob()->lockForUpdate()->firstOrFail();
            $this->ensurePending($lockedStep, $job->status);
            $job->update([
                'status' => JobStatus::Rejected,
                'approved_by' => $user->id,
                'finished_at' => now(),
                'error' => $reason,
            ]);
            $job->events()->create([
                'level' => 'warning',
                'phase' => 'workflow_approval',
                'message' => "Workflow step rejected by {$user->name}: {$reason}",
                'progress' => 100,
                'context' => [
                    'automation_run_id' => $lockedStep->automation_run_id,
                    'automation_step_run_id' => $lockedStep->id,
                ],
                'created_at' => now(),
            ]);
            Audit::record('automation_workflow.step_rejected', $lockedStep, null, [
                'automation_run_id' => $lockedStep->automation_run_id,
                'provisioning_job_id' => $job->id,
                'rejected_by' => $user->id,
                'reason' => $reason,
            ]);

            return $job->id;
        });

        $run = $this->runner->advanceForJob($jobId)?->fresh() ?? $stepRun->run->fresh();
        $this->notifyResolved($stepRun, $user, 'rejected', $reason);

        return $run;
    }

    private function authorizeDecision(AutomationStepRun $stepRun, User $user): void
    {
        $stepRun->loadMissing(['run.virtualMachine.group.members', 'provisioningJob']);
        if (! $this->notifications->canDecide($user, $stepRun)) {
            throw new AuthorizationException('You are not authorized to decide this Workflow approval.');
        }
        $this->ensurePending($stepRun, $stepRun->provisioningJob?->status);
    }

    private function ensurePending(AutomationStepRun $stepRun, ?JobStatus $jobStatus): void
    {
        if ($stepRun->status !== AutomationStepRun::WAITING_APPROVAL
            || $jobStatus !== JobStatus::PendingApproval) {
            throw new ConflictHttpException('This Workflow step is no longer waiting for approval.');
        }
    }

    private function notifyResolved(
        AutomationStepRun $stepRun,
        User $user,
        string $decision,
        ?string $reason = null,
    ): void {
        try {
            $this->notifications->approvalResolved($stepRun->fresh(), $user, $decision, $reason);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
