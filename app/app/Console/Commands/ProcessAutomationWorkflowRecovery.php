<?php

namespace App\Console\Commands;

use App\Models\AutomationStepRun;
use App\Services\AutomationWorkflowRunner;
use App\Services\AutomationWorkflowRunService;
use App\Services\CloudWorker;
use Illuminate\Console\Command;

class ProcessAutomationWorkflowRecovery extends Command
{
    protected $signature = 'intelliconops:process-workflow-recovery {--limit=100}';

    protected $description = 'Release due Workflow retries and enforce immutable step timeouts';

    public function handle(
        AutomationWorkflowRunService $runs,
        AutomationWorkflowRunner $runner,
        CloudWorker $worker,
    ): int {
        $limit = max(1, min((int) $this->option('limit'), 500));
        $released = 0;
        $timedOut = 0;

        AutomationStepRun::query()
            ->where('status', AutomationStepRun::RETRY_WAIT)
            ->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '<=', now())
            ->limit($limit)
            ->get()
            ->each(function (AutomationStepRun $stepRun) use ($runner, &$released): void {
                $runner->advance($stepRun->run);
                $released++;
            });

        AutomationStepRun::query()
            ->whereIn('status', [AutomationStepRun::QUEUED, AutomationStepRun::RUNNING])
            ->whereHas('versionStep', fn ($query) => $query->whereNotNull('timeout_seconds'))
            ->with(['versionStep', 'provisioningJob'])
            ->limit($limit)
            ->get()
            ->each(function (AutomationStepRun $stepRun) use ($runs, $runner, $worker, &$timedOut): void {
                $jobId = $runs->timeout($stepRun);
                if (! $jobId) {
                    return;
                }
                try {
                    $worker->cancelAutomation($jobId);
                } catch (\Throwable $exception) {
                    report($exception);
                }
                $runner->advanceForJob($jobId);
                $timedOut++;
            });

        $this->info("Workflow recovery processed: {$released} due retries released, {$timedOut} attempts timed out.");

        return self::SUCCESS;
    }
}
