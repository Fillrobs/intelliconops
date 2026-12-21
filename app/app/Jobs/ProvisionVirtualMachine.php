<?php

namespace App\Jobs;

use App\Jobs\Middleware\RestoreTraceContext;
use App\Models\ProvisioningJob;
use App\Services\AutomationWorkflowRunner;
use App\Services\CloudWorker;
use App\Support\TraceContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProvisionVirtualMachine implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 960;

    public int $uniqueFor = 960;

    public array $traceContextPayload = [];

    public function __construct(public int $provisioningJobId)
    {
        $this->traceContextPayload = app(TraceContext::class)->toArray();
    }

    public function uniqueId(): string
    {
        return "provision:{$this->provisioningJobId}";
    }

    public function middleware(): array
    {
        return [new RestoreTraceContext];
    }

    public function handle(CloudWorker $worker, AutomationWorkflowRunner $automationWorkflows): void
    {
        $worker->execute(ProvisioningJob::findOrFail($this->provisioningJobId));
        $automationWorkflows->advanceForJob($this->provisioningJobId);
    }
}
