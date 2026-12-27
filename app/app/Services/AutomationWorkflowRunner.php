<?php

namespace App\Services;

use App\Jobs\ManageVirtualMachine;
use App\Jobs\ProvisionAutomationRunTargets;
use App\Models\AutomationRun;
use App\Models\AutomationStepRun;
use App\Models\AutomationWorkflowVersion;
use App\Models\ProvisioningJob;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Support\Audit;
use Illuminate\Validation\ValidationException;

class AutomationWorkflowRunner
{
    private const TERMINAL_STATUSES = [
        AutomationRun::SUCCEEDED,
        AutomationRun::FAILED,
        AutomationRun::CANCELLED,
    ];

    public function __construct(
        private readonly AutomationWorkflowRunService $runs,
        private readonly BlueprintExecutionService $blueprints,
        private readonly AutomationWorkflowNotificationService $notifications,
    ) {}

    public function start(
        AutomationWorkflowVersion $version,
        VirtualMachine $virtualMachine,
        array $workflowInputs,
        User $user,
        array $targetSet = [],
    ): AutomationRun {
        $run = $this->runs->start($version, $virtualMachine, $workflowInputs, $user, $targetSet);

        return $this->advance($run);
    }

    public function advance(AutomationRun $run): AutomationRun
    {
        while (true) {
            $run = AutomationRun::query()
                ->with([
                    'starter',
                    'virtualMachine',
                    'stepRuns.versionStep.blueprintVersion',
                    'stepRuns.nodeVm',
                    'stepRuns.childStepRuns.nodeVm',
                    'stepRuns.childStepRuns.versionStep.blueprintVersion',
                    'stepRuns.childStepRuns.provisioningJob',
                ])
                ->findOrFail($run->id);

            if (in_array($run->status, self::TERMINAL_STATUSES, true)) {
                return $run;
            }

            if ($this->runs->needsProvisioning($run)) {
                if (blank($run->context['provisioning']['job_dispatched_at'] ?? null)) {
                    $this->runs->markProvisioningDispatched($run);
                    ProvisionAutomationRunTargets::dispatch($run->id);
                }

                return $run->fresh();
            }

            $stepRun = $run->stepRuns->first(
                fn (AutomationStepRun $candidate) => $candidate->parent_step_run_id === null
                    && ! in_array($candidate->status, [
                        AutomationStepRun::SUCCEEDED,
                        AutomationStepRun::SKIPPED,
                    ], true),
            );
            if (! $stepRun) {
                return $run->fresh();
            }

            if ($stepRun->versionStep->fan_out) {
                if ($this->advanceFanOut($run, $stepRun)) {
                    continue;
                }

                return $run->fresh();
            }

            if ($stepRun->status === AutomationStepRun::RETRY_WAIT) {
                $stepRun = $this->runs->releaseDueRetry($stepRun);
                if ($stepRun->status === AutomationStepRun::RETRY_WAIT) {
                    return $stepRun->run->fresh();
                }
            }

            if ($stepRun->provisioning_job_id) {
                try {
                    $stepRun = $this->runs->synchronizeJob($stepRun);
                } catch (ValidationException) {
                    return $run->fresh();
                }

                if (in_array($stepRun->status, [AutomationStepRun::SUCCEEDED, AutomationStepRun::READY], true)) {
                    continue;
                }

                if ($stepRun->status === AutomationStepRun::QUEUED) {
                    ManageVirtualMachine::dispatch($stepRun->provisioning_job_id);
                }

                return $stepRun->run->fresh();
            }

            try {
                $stepRun = $this->queueStepJob($run, $stepRun);
            } catch (ValidationException $exception) {
                $this->runs->failStep($stepRun, $exception);

                return $run->fresh();
            }

            if ($stepRun->status === AutomationStepRun::SKIPPED) {
                continue;
            }
            if ($stepRun->status === AutomationStepRun::WAITING_APPROVAL) {
                try {
                    $this->notifications->approvalRequired($stepRun);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
            if ($stepRun->status === AutomationStepRun::QUEUED) {
                ManageVirtualMachine::dispatch($stepRun->provisioning_job_id);
            }

            return $stepRun->run->fresh();
        }
    }

    private function queueStepJob(AutomationRun $run, AutomationStepRun $stepRun): AutomationStepRun
    {
        $condition = $this->runs->evaluateCondition($stepRun);
        if ($condition !== null && $condition['result'] === false) {
            return $this->runs->skipStep($stepRun->fresh());
        }

        $inputs = $this->runs->resolveStepInputs($stepRun);
        $stepRun = $stepRun->fresh(['versionStep.blueprintVersion', 'nodeVm']);
        if ($stepRun->provisioning_job_id) {
            return $stepRun;
        }
        if (! $run->starter) {
            throw ValidationException::withMessages([
                'automation_workflow_run' => 'The Workflow run starter is unavailable.',
            ]);
        }
        $targetVm = $stepRun->nodeVm ?? $run->virtualMachine;
        if (! $targetVm) {
            throw ValidationException::withMessages([
                'automation_workflow_run' => 'The Workflow step target VM is unavailable.',
            ]);
        }

        $approvalEvidence = $stepRun->attempt_count > 0
            ? $stepRun->attempts()
                ->with('provisioningJob')
                ->latest('attempt')
                ->get()
                ->pluck('provisioningJob')
                ->first(fn (?ProvisioningJob $candidate) => $candidate?->approved_by && $candidate->approved_at)
            : null;

        [$job] = $this->blueprints->queue(
            $stepRun->versionStep->blueprintVersion,
            $targetVm,
            $inputs,
            $run->starter,
            dispatch: false,
            approvalRequired: $stepRun->versionStep->approval_required && ($stepRun->versionStep->blueprintVersion->approved_review_id !== null || $stepRun->attempt_count === 0),
            approvalEvidence: $approvalEvidence,
            workflowStepRunId: $stepRun->id,
        );
        $stepRun = $this->runs->linkJob($stepRun->fresh(), $job);

        Audit::record('automation_workflow.step_queued', $stepRun, null, [
            'automation_run_id' => $run->id,
            'provisioning_job_id' => $job->id,
            'blueprint_version_id' => $stepRun->versionStep->blueprint_version_id,
            'virtual_machine_id' => $targetVm->id,
            'sequence' => $stepRun->sequence,
            'status' => $stepRun->status,
        ]);

        return $stepRun->fresh(['provisioningJob']);
    }

    private function advanceFanOut(AutomationRun $run, AutomationStepRun $parent): bool
    {
        $parent = $this->runs->ensureFanOutChildren($parent);
        $parent->loadMissing([
            'childStepRuns.nodeVm',
            'childStepRuns.versionStep.blueprintVersion',
            'childStepRuns.provisioningJob',
        ]);
        $children = $parent->childStepRuns->sortBy('sequence_in_fanout')->values();

        $failedChild = $children->first(
            fn (AutomationStepRun $child) => in_array($child->status, [
                AutomationStepRun::FAILED,
                AutomationStepRun::CANCELLED,
            ], true),
        );
        if ($failedChild) {
            $this->runs->failFanOutParent($parent, $failedChild);

            return false;
        }

        if ($children->every(fn (AutomationStepRun $child) => in_array($child->status, [
            AutomationStepRun::SUCCEEDED,
            AutomationStepRun::SKIPPED,
        ], true))) {
            $this->runs->succeedFanOutParent($parent);

            return true;
        }

        if ($parent->status === AutomationStepRun::PENDING) {
            $parent = $this->runs->markFanOutParentRunning($parent);
        }

        foreach ($children as $child) {
            if (in_array($child->status, [AutomationStepRun::SUCCEEDED, AutomationStepRun::SKIPPED], true)) {
                continue;
            }

            if ($child->status === AutomationStepRun::RETRY_WAIT) {
                $child = $this->runs->releaseDueRetry($child);
                if ($child->status === AutomationStepRun::RETRY_WAIT) {
                    continue;
                }
            }

            if ($child->provisioning_job_id) {
                try {
                    $child = $this->runs->synchronizeJob($child);
                } catch (ValidationException) {
                    $child = $child->fresh();
                    if (in_array($child->status, [AutomationStepRun::FAILED, AutomationStepRun::CANCELLED], true)) {
                        $this->runs->failFanOutParent($parent, $child);
                    }

                    return false;
                }

                if (in_array($child->status, [AutomationStepRun::SUCCEEDED, AutomationStepRun::READY], true)) {
                    continue;
                }
                if (in_array($child->status, [AutomationStepRun::FAILED, AutomationStepRun::CANCELLED], true)) {
                    $this->runs->failFanOutParent($parent, $child->fresh());

                    return false;
                }
                if ($child->status === AutomationStepRun::QUEUED) {
                    ManageVirtualMachine::dispatch($child->provisioning_job_id);
                }

                continue;
            }

            try {
                $child = $this->queueStepJob($run, $child);
            } catch (ValidationException $exception) {
                $this->runs->failFanOutChild($parent, $child, $exception);
                $this->runs->failFanOutParent($parent, $child->fresh());

                return false;
            }

            if ($child->status === AutomationStepRun::SKIPPED) {
                continue;
            }
            if ($child->status === AutomationStepRun::WAITING_APPROVAL) {
                try {
                    $this->notifications->approvalRequired($child);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
            if ($child->status === AutomationStepRun::QUEUED) {
                ManageVirtualMachine::dispatch($child->provisioning_job_id);
            }
        }

        if ($parent->fresh(['childStepRuns'])->childStepRuns->every(
            fn (AutomationStepRun $child) => in_array($child->status, [
                AutomationStepRun::SUCCEEDED,
                AutomationStepRun::SKIPPED,
            ], true),
        )) {
            $this->runs->succeedFanOutParent($parent);

            return true;
        }

        return false;
    }

    public function advanceForJob(ProvisioningJob|int $job): ?AutomationRun
    {
        $job = $job instanceof ProvisioningJob ? $job->fresh() : ProvisioningJob::findOrFail($job);
        $jobId = $job->id;
        $stepRun = AutomationStepRun::query()
            ->where('provisioning_job_id', $jobId)
            ->first()
            ?? AutomationStepRun::query()
                ->whereHas('attempts', fn ($query) => $query->where('provisioning_job_id', $jobId))
                ->first();

        if ($stepRun) {
            return $this->advance($stepRun->run);
        }
        $runId = (int) ($job->request['automation_run_id'] ?? 0);
        if ($runId <= 0) {
            return null;
        }
        $run = AutomationRun::query()->find($runId);
        if (! $run) {
            return null;
        }
        $run = $this->runs->synchronizeTargetProvisioning($run);

        return in_array($run->status, self::TERMINAL_STATUSES, true) ? $run : $this->advance($run);
    }
}
