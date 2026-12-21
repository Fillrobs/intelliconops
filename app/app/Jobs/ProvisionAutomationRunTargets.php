<?php

namespace App\Jobs;

use App\Jobs\Middleware\RestoreTraceContext;
use App\Models\AutomationRun;
use App\Services\AutomationTargetSetProvisioner;
use App\Services\AutomationWorkflowRunner;
use App\Support\TraceContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProvisionAutomationRunTargets implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public int $uniqueFor = 3600;

    public array $traceContextPayload = [];

    public function __construct(public int $automationRunId)
    {
        $this->traceContextPayload = app(TraceContext::class)->toArray();
    }

    public function uniqueId(): string
    {
        return "automation-provision:{$this->automationRunId}";
    }

    public function middleware(): array
    {
        return [new RestoreTraceContext];
    }

    public function handle(
        AutomationTargetSetProvisioner $provisioner,
        AutomationWorkflowRunner $runner,
    ): void {
        $run = AutomationRun::findOrFail($this->automationRunId);
        if (in_array($run->status, [
            AutomationRun::SUCCEEDED,
            AutomationRun::FAILED,
            AutomationRun::CANCELLED,
        ], true)) {
            return;
        }

        $run = $provisioner->provision($run);
        $runner->advance($run);
    }
}
