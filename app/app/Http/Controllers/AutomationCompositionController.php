<?php

namespace App\Http\Controllers;

use App\Jobs\BuildAutomationComposition;
use App\Jobs\GenerateAutomationComposition;
use App\Models\AutomationCompositionPlan;
use App\Models\AutomationCompositionPlanStep;
use App\Services\AutomationCompositionPlanner;
use App\Services\AutomationCompositionPlanValidator;
use App\Services\AutomationCompositionService;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class AutomationCompositionController extends Controller
{
    public function compose(Request $request, AutomationCompositionPlanner $planner): View
    {
        abort_unless($request->user()->hasPermission('*'), 403);

        return view('workflows.compose', [
            'authoring' => $planner->configuration(),
            'providers' => AutomationCompositionPlanValidator::PROVIDERS,
            'environments' => config('automation-knowledge.environments', []),
            'prefillPrompt' => $request->string('prompt')->toString(),
            'recentPlans' => AutomationCompositionPlan::query()
                ->with('creator')
                ->latest()
                ->limit(10)
                ->get(),
        ]);
    }

    public function plan(Request $request, AutomationCompositionPlanner $planner): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $data = $request->validate([
            'prompt' => ['required', 'string', 'min:20', 'max:4000'],
            'provider' => ['required', Rule::in(AutomationCompositionPlanValidator::PROVIDERS)],
            'os_family' => ['required', Rule::in(['linux', 'windows'])],
            'environment' => ['nullable', Rule::in(array_keys(config('automation-knowledge.environments', [])))],
        ]);
        if (preg_match('/BEGIN (?:RSA |OPENSSH )?PRIVATE KEY|\bpassword\s*[:=]\s*\S+/i', $data['prompt']) === 1) {
            throw ValidationException::withMessages([
                'prompt' => 'Do not include passwords or private keys. Refer to a vault secret by name instead.',
            ]);
        }

        $configuration = $planner->configuration();
        $plan = AutomationCompositionPlan::create([
            'prompt_sha256' => hash('sha256', $data['prompt']),
            'prompt' => $data['prompt'],
            'goal' => Str::limit($data['prompt'], 2000, ''),
            'provider' => $data['provider'],
            'os_family' => $data['os_family'],
            'environment' => $data['environment'] ?? null,
            'generator' => match ($configuration['driver']) {
                'deepseek' => 'deepseek_api',
                'gateway' => 'configured_llm_service',
                default => 'safe_local_planner',
            },
            'model' => $configuration['model'],
            'status' => AutomationCompositionPlan::GENERATING,
            'created_by' => $request->user()->id,
        ]);

        // Generation calls an external model and can take a while, so it runs on
        // the queue. Under a sync queue it completes inline before we inspect the
        // status; under an async queue the plan page polls until it is ready.
        GenerateAutomationComposition::dispatch($plan->id, $data['prompt'], $request->user()->id);
        $plan->refresh();

        if ($plan->status === AutomationCompositionPlan::FAILED) {
            return redirect()
                ->route('workflows.compose')
                ->withInput()
                ->with('error', 'The composition plan could not be generated. '.$plan->error);
        }

        return redirect()->route('workflows.compose.plans.show', $plan);
    }

    public function show(Request $request, AutomationCompositionPlan $plan): View
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $plan->load(['steps.blueprintVersion.blueprint', 'creator']);

        return view('workflows.compose-plan', ['plan' => $plan]);
    }

    public function approve(
        Request $request,
        AutomationCompositionPlan $plan,
        AutomationCompositionService $composer,
    ): RedirectResponse {
        abort_unless($request->user()->hasPermission('*'), 403);
        $composer->approve($plan, $request->user());

        return redirect()
            ->route('workflows.compose.plans.show', $plan)
            ->with('success', 'Plan approved. You can now build the Workflow.');
    }

    public function build(
        Request $request,
        AutomationCompositionPlan $plan,
    ): RedirectResponse {
        abort_unless($request->user()->hasPermission('*'), 403);

        if ($plan->status === AutomationCompositionPlan::PUBLISHED && $plan->workflow) {
            return redirect()->route('workflows.show', $plan->workflow)
                ->with('success', 'This plan has already been built.');
        }
        if (! in_array($plan->status, [
            AutomationCompositionPlan::APPROVED,
            AutomationCompositionPlan::FAILED,
        ], true)) {
            return redirect()->route('workflows.compose.plans.show', $plan)
                ->with('error', 'Only an approved plan can be built.');
        }

        // Mark the plan building and queue the work. Under a sync queue the job
        // runs inline and the plan reaches its terminal state before we inspect
        // it; under an async queue it stays "executing" and the page polls.
        $plan->update(['status' => AutomationCompositionPlan::EXECUTING, 'error' => null]);
        try {
            BuildAutomationComposition::dispatch($plan->id, $request->user()->id);
        } catch (Throwable $exception) {
            report($exception);
            $plan->update(['status' => AutomationCompositionPlan::APPROVED]);

            return redirect()->route('workflows.compose.plans.show', $plan)
                ->with('error', 'The Workflow build could not be queued: '.$exception->getMessage());
        }

        $plan->refresh();

        return match ($plan->status) {
            AutomationCompositionPlan::PUBLISHED => redirect()
                ->route('workflows.show', $plan->workflow)
                ->with('success', 'Workflow composed and published from plan #'.$plan->id.'.'),
            AutomationCompositionPlan::AWAITING_REVIEW => redirect()
                ->route('workflows.compose.plans.show', $plan)
                ->with('success', 'A high-risk Blueprint was authored and is awaiting your review before publication.'),
            AutomationCompositionPlan::FAILED => redirect()
                ->route('workflows.compose.plans.show', $plan)
                ->with('error', 'The Workflow could not be built. '.$plan->error),
            default => redirect()
                ->route('workflows.compose.plans.show', $plan)
                ->with('success', 'Building the Workflow — this page refreshes automatically.'),
        };
    }

    public function reviewPublish(
        Request $request,
        AutomationCompositionPlan $plan,
        AutomationCompositionPlanStep $step,
        AutomationCompositionService $composer,
    ): RedirectResponse {
        abort_unless($request->user()->hasPermission('*'), 403);
        abort_unless($step->automation_composition_plan_id === $plan->id, 404);
        try {
            $composer->reviewAndPublish($plan, $step, $request->user());
        } catch (ValidationException $exception) {
            return redirect()
                ->route('workflows.compose.plans.show', $plan)
                ->with('error', implode(' ', collect($exception->errors())->flatten()->all()));
        }

        return redirect()
            ->route('workflows.compose.plans.show', $plan)
            ->with('success', "Independently approved Blueprint attached to step '{$step->step_key}'.");
    }

    public function status(Request $request, AutomationCompositionPlan $plan): JsonResponse
    {
        abort_unless($request->user()->hasPermission('*'), 403);

        return response()->json([
            'id' => $plan->id,
            'status' => $plan->status,
            'error' => $plan->error,
            'automation_workflow_id' => $plan->automation_workflow_id,
            'steps' => $plan->steps()->orderBy('sequence')->get()
                ->map(fn ($step) => [
                    'step_key' => $step->step_key,
                    'resolution' => $step->resolution,
                    'status' => $step->status,
                    'blueprint_version_id' => $step->blueprint_version_id,
                ])->all(),
        ]);
    }

    public function progress(Request $request, AutomationCompositionPlan $plan): JsonResponse
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $progress = Cache::get('composition:progress:'.$plan->id, []);

        return response()->json([
            'status' => $plan->status,
            'phase' => $progress['phase'] ?? null,
            'thinking' => $progress['thinking'] ?? null,
        ]);
    }

    public function cancel(Request $request, AutomationCompositionPlan $plan): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        abort_unless(in_array($plan->status, [
            AutomationCompositionPlan::DRAFT,
            AutomationCompositionPlan::GENERATING,
            AutomationCompositionPlan::PLAN_READY,
            AutomationCompositionPlan::APPROVED,
            AutomationCompositionPlan::EXECUTING,
            AutomationCompositionPlan::AWAITING_REVIEW,
        ], true), 409, 'Only a plan that has not finished can be cancelled.');
        $plan->update(['status' => AutomationCompositionPlan::CANCELLED]);
        Cache::forget('composition:progress:'.$plan->id);
        Audit::record('automation_composition.plan_cancelled', $plan, null, ['status' => $plan->status]);

        return redirect()->route('workflows.compose')->with('success', 'Composition plan cancelled.');
    }
}
