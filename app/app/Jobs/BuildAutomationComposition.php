<?php

namespace App\Jobs;

use App\Models\AutomationCompositionPlan;
use App\Models\User;
use App\Services\AutomationCompositionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class BuildAutomationComposition implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public int $uniqueFor = 3600;

    public function __construct(public int $planId, public int $userId) {}

    public function uniqueId(): string
    {
        return "composition-build:{$this->planId}";
    }

    public function handle(AutomationCompositionService $service): void
    {
        $plan = AutomationCompositionPlan::find($this->planId);
        $user = User::find($this->userId);
        if (! $plan || ! $user) {
            return;
        }

        // execute() is fail-closed and never throws for in-build failures; it
        // records the failure on the plan itself.
        $service->execute($plan, $user);
    }

    public function failed(?Throwable $exception): void
    {
        AutomationCompositionPlan::whereKey($this->planId)
            ->where('status', AutomationCompositionPlan::EXECUTING)
            ->update([
                'status' => AutomationCompositionPlan::FAILED,
                'error' => $exception?->getMessage() ?: 'The queued Workflow build failed unexpectedly.',
            ]);
    }
}
