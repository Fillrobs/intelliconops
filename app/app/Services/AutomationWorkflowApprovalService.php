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

    public function canDecide(User $user, AutomationStepRun $stepRun, string $permission = 'jobs.approve'): bool
    {
        $job = $stepRun->provisioningJob;
        $release = app(BlueprintExecutionReleaseService::class);
        $allowed = $job && $release->governed($job)
            ? $release->canOperationalDecide($job, $user, $permission)
            : $this->notifications->canDecide($user, $stepRun);

        return $allowed
            && $stepRun->status === AutomationStepRun::WAITING_APPROVAL
            && $stepRun->provisioningJob?->status === JobStatus::PendingApproval;
    }

    public function approve(AutomationStepRun $stepRun, User $user, ?string $comment = null): AutomationRun
    {
        $this->authorizeDecision($stepRun, $user, 'jobs.approve');

        $jobId = DB::transaction(function () use ($stepRun, $user, $comment): int {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $job = $lockedStep->provisioningJob()->lockForUpdate()->firstOrFail();
            $this->ensurePending($lockedStep, $job->status);
            $release = app(BlueprintExecutionReleaseService::class);
            $governed = $release->governed($job);
            if (! $governed) {
                $release->verifyReleased($job);
            }
            abort_if($governed && ! $release->canOperationalDecide($job, $user, 'jobs.approve'), 403);
            $job->update([
                'status' => $governed ? JobStatus::PendingRelease : JobStatus::Queued,
                'approved_by' => $user->id,
                'approved_at' => now(),
                'error' => null,
            ]);
            $release->recordOperationalDecision($job, $user, 'approved', $comment);
            $job->events()->create([
                'phase' => 'workflow_approval',
                'message' => "Workflow step approved by {$user->name}.".($governed ? ' Awaiting operator release.' : ''),
                'progress' => 10,
                'context' => [
                    'automation_run_id' => $lockedStep->automation_run_id,
                    'automation_step_run_id' => $lockedStep->id,
                    'comment' => $comment,
                ],
                'created_at' => now(),
            ]);
            Audit::record('automation_workflow.step_approved', $lockedStep, null, [
                'automation_run_id' => $lockedStep->automation_run_id,
                'provisioning_job_id' => $job->id,
                'approved_by' => $user->id,
                'comment' => $comment,
            ]);

            return $job->id;
        });

        $run = $this->runner->advanceForJob($jobId)?->fresh() ?? $stepRun->run->fresh();
        $this->notifyResolved($stepRun, $user, 'approved');

        return $run;
    }

    public function reject(AutomationStepRun $stepRun, User $user, string $reason): AutomationRun
    {
        $this->authorizeDecision($stepRun, $user, 'jobs.reject');
        $reason = trim($reason);

        $jobId = DB::transaction(function () use ($stepRun, $user, $reason): int {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $job = $lockedStep->provisioningJob()->lockForUpdate()->firstOrFail();
            $this->ensurePending($lockedStep, $job->status);
            $release = app(BlueprintExecutionReleaseService::class);
            abort_if($release->governed($job) && ! $release->canOperationalDecide($job, $user, 'jobs.reject'), 403);
            $job->update([
                'status' => JobStatus::Rejected,
                'approved_by' => $user->id,
                'finished_at' => now(),
                'error' => $reason,
            ]);
            $release->recordOperationalDecision($job, $user, 'declined', $reason);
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

    private function authorizeDecision(AutomationStepRun $stepRun, User $user, string $permission): void
    {
        $stepRun->loadMissing(['run.virtualMachine.group.members', 'provisioningJob']);
        $job = $stepRun->provisioningJob;
        $release = app(BlueprintExecutionReleaseService::class);
        if ($job && $release->governed($job)
            ? ! $release->canOperationalDecide($job, $user, $permission)
            : ! $this->notifications->canDecide($user, $stepRun)) {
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
