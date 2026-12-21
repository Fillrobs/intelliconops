<?php

namespace App\Jobs;

use App\Models\AutomationCompositionPlan;
use App\Models\AutomationCompositionPlanStep;
use App\Models\User;
use App\Services\AutomationCompositionPlanner;
use App\Support\Audit;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class GenerateAutomationComposition implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 300;

    public function __construct(
        public int $planId,
        public string $prompt,
        public int $userId,
    ) {}

    public function uniqueId(): string
    {
        return "composition-generate:{$this->planId}";
    }

    public function handle(AutomationCompositionPlanner $planner): void
    {
        $plan = AutomationCompositionPlan::find($this->planId);
        $user = User::find($this->userId);
        if (! $plan || ! $user || $plan->status !== AutomationCompositionPlan::GENERATING) {
            return;
        }

        try {
            $result = $planner->plan(
                $this->prompt,
                $plan->provider,
                $plan->os_family,
                function (string $type, string $text) use ($plan): void {
                    $key = 'composition:progress:'.$plan->id;
                    $current = Cache::get($key, []);
                    $current[$type] = $type === 'thinking' ? Str::limit($text, 24000, '') : $text;
                    Cache::put($key, $current, now()->addMinutes(15));
                },
                $user,
                [
                    'type' => 'workflow_composition',
                    'id' => (string) $plan->id,
                    'label' => 'Workflow composition plan #'.$plan->id,
                ],
                environment: $plan->environment,
            );
        } catch (ValidationException $exception) {
            $plan->update([
                'status' => AutomationCompositionPlan::FAILED,
                'error' => collect($exception->errors())->flatten()->implode(' ') ?: 'The plan did not pass validation.',
            ]);

            return;
        } catch (Throwable $exception) {
            $plan->update([
                'status' => AutomationCompositionPlan::FAILED,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        DB::transaction(function () use ($plan, $result): void {
            // Respect a cancellation or reconciliation that happened while the
            // model was still responding.
            $fresh = AutomationCompositionPlan::query()->lockForUpdate()->find($plan->id);
            if (! $fresh || $fresh->status !== AutomationCompositionPlan::GENERATING) {
                return;
            }
            $fresh->update([
                'goal' => $result['plan']['goal'],
                'risk_level' => $result['plan']['risk_level'],
                'plan_json' => $result['plan'],
                'plan_checksum' => $result['checksum'],
                'generator' => $result['generator'],
                'model' => $result['model'],
                'knowledge_source_ids' => collect($result['knowledge_sources'])->pluck('id')->all(),
                'status' => AutomationCompositionPlan::PLAN_READY,
                'error' => null,
            ]);
            $fresh->steps()->delete();
            foreach ($result['plan']['steps'] as $step) {
                $fresh->steps()->create([
                    'step_key' => $step['step_key'],
                    'sequence' => $step['sequence'],
                    'resolution' => $step['resolution'],
                    'blueprint_version_id' => $step['resolution'] === AutomationCompositionPlanStep::REUSE
                        ? ($step['blueprint']['blueprint_version_id'] ?? null)
                        : null,
                    'status' => AutomationCompositionPlanStep::PENDING,
                    'step_json' => $step,
                ]);
            }
        });

        Audit::record('automation_composition.plan_generated', $plan->fresh(), null, [
            'provider' => $plan->provider,
            'os_family' => $plan->os_family,
            'generator' => $result['generator'],
            'model' => $result['model'],
            'prompt_sha256' => $plan->prompt_sha256,
            'plan_checksum' => $result['checksum'],
            'step_count' => count($result['plan']['steps']),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        AutomationCompositionPlan::whereKey($this->planId)
            ->where('status', AutomationCompositionPlan::GENERATING)
            ->update([
                'status' => AutomationCompositionPlan::FAILED,
                'error' => $exception?->getMessage() ?: 'Composition planning failed unexpectedly.',
            ]);
    }
}
