<?php

namespace App\Console\Commands;

use App\Models\AutomationCompositionPlan;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ReconcileStuckCompositions extends Command
{
    protected $signature = 'intelliconops:reconcile-compositions {--minutes=15}';

    protected $description = 'Fail composition plans stuck generating or building beyond a timeout (e.g. after a worker restart)';

    public function handle(): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $cutoff = now()->subMinutes($minutes);

        $stuck = AutomationCompositionPlan::query()
            ->whereIn('status', [AutomationCompositionPlan::GENERATING, AutomationCompositionPlan::EXECUTING])
            ->where('updated_at', '<', $cutoff)
            ->get();

        foreach ($stuck as $plan) {
            $wasGenerating = $plan->status === AutomationCompositionPlan::GENERATING;
            $plan->update([
                'status' => AutomationCompositionPlan::FAILED,
                'error' => 'The '.($wasGenerating ? 'plan generation' : 'Workflow build')
                    ." did not complete within {$minutes} minutes and was reset. Please try again.",
            ]);
            Cache::forget('composition:progress:'.$plan->id);
            Audit::record('automation_composition.reconciled', $plan, null, [
                'previous_status' => $wasGenerating ? 'generating' : 'executing',
                'minutes' => $minutes,
            ]);
        }

        $this->info("Reconciled {$stuck->count()} stuck composition plan(s).");

        return self::SUCCESS;
    }
}
