<?php

namespace App\Jobs;

use App\Enums\JobStatus;
use App\Jobs\Middleware\RestoreTraceContext;
use App\Models\IacRun;
use App\Services\IacDeploymentManager;
use App\Support\Audit;
use App\Support\TraceContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ApplyIacPlan implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 960;

    public int $uniqueFor = 960;

    public array $traceContextPayload = [];

    public function __construct(public string $iacRunId)
    {
        $this->traceContextPayload = app(TraceContext::class)->toArray();
    }

    public function uniqueId(): string
    {
        return "iac-apply:{$this->iacRunId}";
    }

    public function middleware(): array
    {
        return [new RestoreTraceContext];
    }

    public function handle(IacDeploymentManager $manager): void
    {
        $outcome = $manager->applyQueued(IacRun::findOrFail($this->iacRunId));
        $applyRun = $outcome['run']->loadMissing('deployment.workflowStep.run.job.virtualMachine');
        if ($applyRun->operation === 'destroy') {
            return;
        }
        $step = $applyRun->deployment?->workflowStep;
        if (! $step) {
            return;
        }

        $job = $step->run->job;
        if ($job->fresh()->status === JobStatus::Cancelled && ! $outcome['ok']) {
            return;
        }
        if (! $outcome['ok']) {
            $message = $applyRun->error_summary ?: 'The approved OpenTofu plan could not be applied.';
            $step->fail($message);
            $step->run->finish('failed');
            $job->update(['status' => JobStatus::Failed, 'error' => $message, 'finished_at' => now()]);
            $job->virtualMachine->update(['status' => 'error']);
            $job->events()->create([
                'level' => 'error', 'phase' => 'iac_apply', 'message' => $message,
                'progress' => 100, 'created_at' => now(),
            ]);
            app(\App\Services\BlueprintExecutionEvidenceService::class)->captureAfter($job, app(\App\Services\CloudWorker::class));
            app(\App\Services\AutomationWorkflowRunner::class)->advanceForJob($job->id);

            return;
        }

        $outputs = $applyRun->result['outputs'] ?? [];
        $step->succeed([
            ...$outputs,
            'deployment_id' => $applyRun->iac_deployment_id,
            'apply_run_id' => $applyRun->id,
        ]);
        $step->run->update(['status' => 'running', 'finished_at' => null]);
        $job->update([
            'status' => JobStatus::Queued,
            'result' => $outputs,
            'error' => null,
            'finished_at' => null,
        ]);
        $job->events()->create([
            'phase' => 'iac_apply',
            'message' => 'The exact approved OpenTofu plan was applied. Blueprint execution has been queued to resume.',
            'progress' => 50,
            'context' => ['deployment_id' => $applyRun->iac_deployment_id, 'apply_run_id' => $applyRun->id],
            'created_at' => now(),
        ]);
        Audit::record('blueprint.iac_applied', $step, null, [
            'job_id' => $job->id,
            'deployment_id' => $applyRun->iac_deployment_id,
            'apply_run_id' => $applyRun->id,
        ]);
        ProvisionVirtualMachine::dispatch($job->id);
    }
}
