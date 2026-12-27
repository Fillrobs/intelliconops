<?php

namespace App\Http\Controllers;

use App\Models\AutomationCompositionPlan;
use App\Models\AutomationRun;
use App\Models\AutomationStepRun;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\AutomationWorkflowApprovalService;
use App\Services\AutomationWorkflowRunner;
use App\Services\AutomationWorkflowRunService;
use App\Services\CloudWorker;
use App\Services\ConnectivityHealthService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use JsonException;

class AutomationWorkflowController extends Controller
{
    public function index(Request $request, ConnectivityHealthService $connectivity): View
    {
        $workflows = AutomationWorkflow::query()
            ->where('status', AutomationWorkflowVersion::PUBLISHED)
            ->whereHas('versions', fn (Builder $query) => $query->where('status', AutomationWorkflowVersion::PUBLISHED))
            ->with(['versions' => fn ($query) => $query
                ->where('status', AutomationWorkflowVersion::PUBLISHED)
                ->with('steps.blueprintVersion.blueprint')])
            ->orderBy('label')
            ->get();
        $accounts = CloudAccount::query()->where('enabled', true)->get();
        $accountConnectivity = $connectivity->forAccounts($accounts);
        $providerConnectivity = $workflows
            ->map(fn (AutomationWorkflow $workflow) => $workflow->versions->first()?->steps->first()?->blueprintVersion?->blueprint?->provider)
            ->filter()
            ->unique()
            ->mapWithKeys(fn (string $provider) => [
                $provider => $connectivity->forProvider($provider, $accounts, $accountConnectivity),
            ])
            ->all();

        return view('workflows.index', [
            'workflows' => $workflows,
            'providerConnectivity' => $providerConnectivity,
            'recentRuns' => $this->visibleRuns($request)
                ->latest()
                ->limit(20)
                ->get(),
        ]);
    }

    public function show(
        Request $request,
        AutomationWorkflow $workflow,
        ConnectivityHealthService $connectivity,
    ): View {
        $version = $this->publishedVersion($workflow);
        $provider = $version->steps->first()?->blueprintVersion?->blueprint?->provider;
        $groupIds = $request->user()->visibleVmGroupIds()
            ?? VmGroup::query()->pluck('id')->all();

        $accounts = CloudAccount::query()
            ->where('provider', $provider)
            ->where('enabled', true)
            ->get();
        $accountConnectivity = $connectivity->forAccounts($accounts);
        $providerConnectivity = $connectivity->forProvider(
            (string) $provider,
            $accounts,
            $accountConnectivity,
        );

        $manageableVirtualMachines = VirtualMachine::query()
            ->with(['group.members', 'cloudAccount'])
            ->whereIn('vm_group_id', $groupIds)
            ->when($provider, fn (Builder $query) => $query->where('provider', $provider))
            ->whereIn('status', ['running', 'configuration_failed'])
            ->where(fn (Builder $query) => $query
                ->whereNotNull('private_ip')
                ->orWhereNotNull('public_ip'))
            ->whereHas('cloudAccount', fn (Builder $query) => $query->where('enabled', true))
            ->orderBy('name')
            ->get()
            ->filter(fn (VirtualMachine $virtualMachine) => Gate::forUser($request->user())->allows('manage', $virtualMachine));
        $virtualMachines = $manageableVirtualMachines
            ->filter(fn (VirtualMachine $virtualMachine) => ($accountConnectivity[$virtualMachine->cloud_account_id]['reachable'] ?? false) === true);

        $compositionPlan = AutomationCompositionPlan::query()
            ->where('automation_workflow_id', $workflow->id)
            ->latest()
            ->first();

        return view('workflows.show', [
            'workflow' => $workflow,
            'version' => $version,
            'provider' => $provider,
            'virtualMachines' => $virtualMachines,
            'compositionPlan' => $compositionPlan,
            'roles' => $version->steps->pluck('target_role')->filter()->unique()->values(),
            'targetRoles' => $version->target_roles ?? [],
            'providerConnectivity' => $providerConnectivity,
            'blockedTargetCount' => $manageableVirtualMachines->count() - $virtualMachines->count(),
            'recentRuns' => $this->visibleRuns($request)
                ->where('automation_workflow_id', $workflow->id)
                ->latest()
                ->limit(20)
                ->get(),
        ]);
    }

    public function store(
        Request $request,
        AutomationWorkflow $workflow,
        AutomationWorkflowRunner $runner,
    ): RedirectResponse {
        $version = $this->publishedVersion($workflow);
        $data = $request->validate([
            'virtual_machine_id' => ['required', 'integer', 'exists:virtual_machines,id'],
            'workflow_inputs' => ['nullable', 'array'],
            'target_set' => ['nullable', 'array'],
            'target_set.*' => ['required', 'array'],
        ]);
        $virtualMachine = VirtualMachine::query()
            ->with(['group.members', 'cloudAccount'])
            ->findOrFail($data['virtual_machine_id']);

        $run = $runner->start(
            $version,
            $virtualMachine,
            $this->normaliseInputs($data['workflow_inputs'] ?? [], $version->input_schema ?? []),
            $request->user(),
            $data['target_set'] ?? [],
        );

        return redirect()
            ->route('workflows.runs.show', $run)
            ->with('success', "Workflow run #{$run->id} started.");
    }

    public function run(
        Request $request,
        AutomationRun $run,
        AutomationWorkflowApprovalService $approvals,
        AutomationWorkflowRunService $runs,
    ): View {
        $this->loadRun($run);
        abort_unless($run->virtualMachine, 404);
        $this->authorize('view', $run->virtualMachine);
        $pendingApproval = $run->stepRuns->first(
            fn (AutomationStepRun $stepRun) => $stepRun->status === AutomationStepRun::WAITING_APPROVAL,
        );
        $canManage = Gate::forUser($request->user())->allows('manage', $run->virtualMachine);
        $targetProvisioningJobIds = collect($run->context['provisioning']['jobs'] ?? [])
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->all();
        $targetProvisioningJobs = ProvisioningJob::query()
            ->with(['virtualMachine', 'requestSnapshot.blueprintVersion'])
            ->whereIn('id', $targetProvisioningJobIds)
            ->orderBy('id')
            ->get();

        return view('workflows.run', [
            'run' => $run,
            'targetProvisioningJobs' => $targetProvisioningJobs,
            'pendingApproval' => $pendingApproval,
            'canDecideApproval' => $pendingApproval
                ? $approvals->canDecide($request->user(), $pendingApproval)
                : false,
            'canRejectApproval' => $pendingApproval ? $approvals->canDecide($request->user(), $pendingApproval, 'jobs.reject') : false,
            'canCancel' => $canManage
                && ! in_array($run->status, [AutomationRun::SUCCEEDED, AutomationRun::FAILED, AutomationRun::CANCELLED], true),
            'retryableStep' => $canManage ? $run->stepRuns->first(
                fn (AutomationStepRun $stepRun) => $runs->canRetry($stepRun),
            ) : null,
            'isActive' => in_array($run->status, [
                AutomationRun::QUEUED,
                AutomationRun::RUNNING,
                AutomationRun::WAITING_APPROVAL,
                AutomationRun::WAITING_RELEASE,
            ], true),
        ]);
    }

    public function approve(
        Request $request,
        AutomationRun $run,
        AutomationStepRun $stepRun,
        AutomationWorkflowApprovalService $approvals,
    ): RedirectResponse {
        $this->authorizeStepRun($run, $stepRun);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);
        $approvals->approve($stepRun, $request->user(), $data['comment'] ?? null);
        $waitingRelease = $stepRun->provisioningJob?->fresh()->status === \App\Enums\JobStatus::PendingRelease;

        return redirect()
            ->route('workflows.runs.show', $run)
            ->with('success', 'Step '.($stepRun->sequence + 1).' approved. '.($waitingRelease ? 'Awaiting independent operator release.' : 'Workflow execution has resumed.'));
    }

    public function reject(
        Request $request,
        AutomationRun $run,
        AutomationStepRun $stepRun,
        AutomationWorkflowApprovalService $approvals,
    ): RedirectResponse {
        $this->authorizeStepRun($run, $stepRun);
        $governed = $stepRun->provisioningJob && app(\App\Services\BlueprintExecutionReleaseService::class)->governed($stepRun->provisioningJob);
        $data = $request->validate(['reason' => [$governed ? 'nullable' : 'required', 'string', 'max:1000']]);
        $approvals->reject($stepRun, $request->user(), filled($data['reason'] ?? null) ? $data['reason'] : 'Declined by '.$request->user()->name.'.');

        return redirect()
            ->route('workflows.runs.show', $run)
            ->with('success', 'Step '.($stepRun->sequence + 1).' rejected. The Workflow has stopped.');
    }

    public function retry(
        Request $request,
        AutomationRun $run,
        AutomationStepRun $stepRun,
        AutomationWorkflowRunService $runs,
        AutomationWorkflowRunner $runner,
    ): RedirectResponse {
        $this->authorizeStepRun($run, $stepRun, manage: true);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $runs->retry($stepRun, $request->user(), $data['reason']);
        $runner->advance($run->fresh());

        return redirect()
            ->route('workflows.runs.show', $run)
            ->with('success', 'A new immutable attempt has been queued for step '.($stepRun->sequence + 1).'.');
    }

    public function cancel(
        Request $request,
        AutomationRun $run,
        AutomationWorkflowRunService $runs,
        CloudWorker $worker,
    ): RedirectResponse {
        $run->loadMissing('virtualMachine.group.members');
        abort_unless($run->virtualMachine, 404);
        $this->authorize('manage', $run->virtualMachine);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $reason = trim($data['reason'] ?? '') ?: "Cancelled by {$request->user()->name}.";
        $jobId = $runs->cancel($run, $request->user(), $reason);
        if ($jobId) {
            try {
                $worker->cancelAutomation($jobId);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return redirect()
            ->route('workflows.runs.show', $run)
            ->with('success', 'Workflow run cancelled.');
    }

    public function status(Request $request, AutomationRun $run): JsonResponse
    {
        $run->load(['virtualMachine.group.members', 'stepRuns.provisioningJob']);
        abort_unless($run->virtualMachine, 404);
        $this->authorize('view', $run->virtualMachine);

        return response()->json([
            'id' => $run->id,
            'status' => $run->status,
            'updated_at' => $run->updated_at?->toISOString(),
            'completed_at' => $run->completed_at?->toISOString(),
            'error' => $run->error,
            'steps' => $run->stepRuns->map(fn ($step) => [
                'sequence' => $step->sequence,
                'status' => $step->status,
                'condition_result' => $step->condition_result,
                'verification_status' => $step->verification_status,
                'attempt_count' => $step->attempt_count,
                'failure_class' => $step->failure_class,
                'retryable' => $step->retryable,
                'next_attempt_at' => $step->next_attempt_at?->toISOString(),
                'provisioning_job_id' => $step->provisioning_job_id,
                'job_status' => $step->provisioningJob?->status?->value,
            ])->values(),
        ])->header('Cache-Control', 'no-store, private');
    }

    private function publishedVersion(AutomationWorkflow $workflow): AutomationWorkflowVersion
    {
        abort_unless($workflow->status === AutomationWorkflowVersion::PUBLISHED, 404);

        return $workflow->versions()
            ->where('status', AutomationWorkflowVersion::PUBLISHED)
            ->with('steps.blueprintVersion.blueprint')
            ->firstOrFail();
    }

    private function visibleRuns(Request $request): Builder
    {
        $groupIds = $request->user()->visibleVmGroupIds()
            ?? VmGroup::query()->pluck('id')->all();

        return AutomationRun::query()
            ->with(['workflow', 'version', 'virtualMachine.group', 'starter', 'stepRuns.versionStep'])
            ->whereHas('virtualMachine', fn (Builder $query) => $query->whereIn('vm_group_id', $groupIds));
    }

    private function loadRun(AutomationRun $run): void
    {
        $run->load([
            'workflow',
            'version',
            'virtualMachine.group.members',
            'virtualMachine.cloudAccount',
            'starter',
            'stepRuns.versionStep.blueprintVersion.blueprint',
            'stepRuns.provisioningJob.approver',
            'stepRuns.requestSnapshot',
            'stepRuns.attempts.provisioningJob',
            'stepRuns.nodeVm',
            'stepRuns.childStepRuns.nodeVm',
            'stepRuns.childStepRuns.provisioningJob',
        ]);
    }

    private function authorizeStepRun(AutomationRun $run, AutomationStepRun $stepRun, bool $manage = false): void
    {
        abort_unless($stepRun->automation_run_id === $run->id, 404);
        $run->loadMissing('virtualMachine.group.members');
        abort_unless($run->virtualMachine, 404);
        $this->authorize($manage ? 'manage' : 'view', $run->virtualMachine);
    }

    private function normaliseInputs(array $inputs, array $schema): array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $unknown = array_diff(array_keys($inputs), array_keys($properties));
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'workflow_inputs' => 'Workflow inputs contain undeclared fields: '.implode(', ', $unknown).'.',
            ]);
        }
        $normalised = [];

        foreach ($inputs as $key => $value) {
            $type = $properties[$key]['type'] ?? 'string';
            if ($value === '' && ! in_array($key, $schema['required'] ?? [], true)) {
                continue;
            }

            try {
                $normalised[$key] = match ($type) {
                    'integer' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
                    'number' => is_numeric($value) ? (float) $value : null,
                    'boolean' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
                    'object', 'array' => is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value,
                    default => $value,
                };
            } catch (JsonException) {
                throw ValidationException::withMessages([
                    "workflow_inputs.{$key}" => "{$key} must contain valid JSON.",
                ]);
            }
        }

        return $normalised;
    }
}
