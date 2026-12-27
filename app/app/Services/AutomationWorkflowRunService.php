<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\AutomationRun;
use App\Models\AutomationStepAttempt;
use App\Models\AutomationStepRun;
use App\Models\AutomationWorkflowVersion;
use App\Models\AutomationWorkflowVersionStep;
use App\Models\ProvisioningJob;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

class AutomationWorkflowRunService
{
    private const WORKFLOW_INPUT_PATTERN = '/^\{\{\s*workflow\.inputs\.([a-z][a-z0-9_]{0,63})\s*\}\}$/';

    private const STEP_OUTPUT_PATTERN = '/^\{\{\s*steps\.([a-z][a-z0-9_]{1,63})\.outputs\.([a-z][a-z0-9_]{0,63})\s*\}\}$/';

    private const AGGREGATE_PATTERN = '/^\{\{\s*steps\.([a-z][a-z0-9_]{1,63})\.outputs\[\*\]\.([a-z][a-z0-9_]{0,63})\s*\}\}$/';

    public function __construct(
        private readonly AutomationWorkflowDefinitionValidator $definitions,
        private readonly BlueprintOutputService $contracts,
        private readonly AutomationWorkflowFailureClassifier $failures,
        private readonly ConnectivityHealthService $connectivity,
        private readonly AutomationTargetSetProvisioner $provisioner,
    ) {}

    public function start(
        AutomationWorkflowVersion $version,
        VirtualMachine $virtualMachine,
        array $workflowInputs,
        User $user,
        array $targetSet = [],
    ): AutomationRun {
        $version->loadMissing(['workflow', 'steps.blueprintVersion.blueprint']);
        $virtualMachine->loadMissing(['group.members', 'cloudAccount']);

        if (! $version->is_published || ! $version->workflow || $version->workflow->status !== 'published') {
            $this->fail('Only a published Automation Workflow version can be started.');
        }
        if ($version->steps->contains(fn ($step) => ! $step->blueprintVersion?->isExecutionEligible())) {
            $this->fail('A pinned Blueprint version requires independent catalogue approval before this workflow can start.');
        }
        $this->validateTargetVm($virtualMachine, $user);

        $validated = $this->definitions->validateVersion($version);
        if (! hash_equals($validated['checksum'], (string) $version->definition_checksum)) {
            $this->fail('The published Automation Workflow definition checksum is invalid.');
        }

        ['role_vm_target_set' => $vmTargetSet, 'provisioning_specs' => $provisioningSpecs] = $this->provisioner->split($version, $targetSet, $virtualMachine, $user);
        $roleVms = $this->resolveRoleTargets($version, $vmTargetSet, $user);
        $stepTargets = $this->resolveStepTargets($version, $virtualMachine, $roleVms, array_keys($provisioningSpecs));

        $resolvedWorkflowInputs = $this->contracts->validateInputs($workflowInputs, $version->input_schema);

        return DB::transaction(function () use (
            $version,
            $virtualMachine,
            $roleVms,
            $provisioningSpecs,
            $stepTargets,
            $user,
            $resolvedWorkflowInputs,
        ): AutomationRun {
            $contextSteps = [];
            foreach ($version->steps as $step) {
                $targetVm = $stepTargets[$step->step_key];
                $provisioned = array_key_exists($step->target_role, $provisioningSpecs);
                $contextSteps[$step->step_key] = [
                    'sequence' => $step->sequence,
                    'status' => AutomationStepRun::PENDING,
                    'blueprint_id' => $step->blueprintVersion->blueprint_id,
                    'blueprint_version_id' => $step->blueprint_version_id,
                    'blueprint_version' => $step->blueprintVersion->version,
                    'target_role' => $step->target_role,
                    'fan_out' => $step->fan_out,
                    'target' => $step->fan_out
                        ? [
                            'role' => $step->target_role,
                            'provisioned' => $provisioned,
                            'virtual_machines' => array_map(
                                fn (VirtualMachine $vm) => [
                                    'virtual_machine_id' => $vm->id,
                                    'external_id' => $vm->external_id,
                                    'provider' => $vm->provider,
                                ],
                                $roleVms[$step->target_role] ?? [],
                            ),
                        ]
                        : ($targetVm
                            ? [
                                'virtual_machine_id' => $targetVm->id,
                                'external_id' => $targetVm->external_id,
                                'provider' => $targetVm->provider,
                            ]
                            : [
                                'role' => $step->target_role,
                                'provisioned' => true,
                            ]),
                    'condition' => $step->condition,
                    'retry_policy' => $step->retry_policy,
                    'timeout_seconds' => $step->timeout_seconds,
                    'condition_result' => null,
                    'resolved_inputs' => null,
                    'outputs' => null,
                    'provisioning_job_id' => null,
                    'request_snapshot_id' => null,
                    'verification_status' => null,
                    'attempt_count' => 0,
                    'failure_class' => null,
                    'retryable' => false,
                    'next_attempt_at' => null,
                    'error' => null,
                ];
            }
            $normalizedTargetSet = [];
            foreach ($roleVms as $role => $vms) {
                $normalizedTargetSet[$role] = array_map(fn (VirtualMachine $vm) => $vm->id, $vms);
            }
            foreach (array_keys($provisioningSpecs) as $role) {
                $normalizedTargetSet[$role] = [];
            }
            $run = AutomationRun::create([
                'automation_workflow_id' => $version->automation_workflow_id,
                'automation_workflow_version_id' => $version->id,
                'virtual_machine_id' => $virtualMachine->id,
                'target_set' => $normalizedTargetSet,
                'provisioning_specs' => $provisioningSpecs === [] ? null : $provisioningSpecs,
                'status' => AutomationRun::QUEUED,
                'workflow_inputs' => $resolvedWorkflowInputs,
                'context' => [
                    'definition_checksum' => $version->definition_checksum,
                    'workflow_inputs' => $resolvedWorkflowInputs,
                    'target' => [
                        'virtual_machine_id' => $virtualMachine->id,
                        'external_id' => $virtualMachine->external_id,
                        'provider' => $virtualMachine->provider,
                        'target_set' => $normalizedTargetSet,
                    ],
                    'provisioning' => $provisioningSpecs === [] ? null : [
                        'specs' => $provisioningSpecs,
                        'job_dispatched_at' => null,
                    ],
                    'steps' => $contextSteps,
                ],
                'started_by' => $user->id,
            ]);
            foreach ($version->steps as $step) {
                $run->stepRuns()->create([
                    'automation_workflow_version_step_id' => $step->id,
                    'sequence' => $step->sequence,
                    'status' => AutomationStepRun::PENDING,
                    'node_vm_id' => $stepTargets[$step->step_key]?->id,
                ]);
            }
            Audit::record('automation_workflow.run_started', $run, null, [
                'automation_workflow_id' => $version->automation_workflow_id,
                'automation_workflow_version_id' => $version->id,
                'virtual_machine_id' => $virtualMachine->id,
                'target_set' => $normalizedTargetSet,
                'definition_checksum' => $version->definition_checksum,
                'step_count' => $version->steps->count(),
            ]);

            return $run->fresh(['workflow', 'version', 'virtualMachine', 'stepRuns.versionStep.blueprintVersion']);
        });
    }

    public function needsProvisioning(AutomationRun $run): bool
    {
        return $this->provisioner->needsProvisioning($run);
    }

    public function markProvisioningDispatched(AutomationRun $run): void
    {
        $this->provisioner->markProvisioningDispatched($run);
    }

    public function synchronizeTargetProvisioning(AutomationRun $run): AutomationRun
    {
        return $this->provisioner->synchronize($run);
    }

    private function validateTargetVm(VirtualMachine $virtualMachine, User $user): void
    {
        Gate::forUser($user)->authorize('manage', $virtualMachine);
        if (! $virtualMachine->cloudAccount?->enabled) {
            $this->fail('The target VM cloud account is disabled.');
        }
        if (! in_array($virtualMachine->status, ['running', 'configuration_failed'], true)) {
            $this->fail('An Automation Workflow can target only a running or configuration-failed VM.');
        }
        if (blank($virtualMachine->public_ip) && blank($virtualMachine->private_ip)) {
            $this->fail('The target VM has no reachable address for Automation Workflow execution.');
        }
        $connectivity = $this->connectivity->forAccount($virtualMachine->cloudAccount);
        if (! $connectivity['reachable']) {
            $this->fail('The target VM automation path is unavailable: '.$connectivity['message']);
        }
    }

    /**
     * @param  array<string, array<int, int>>  $targetSet
     * @return array<string, array<int, VirtualMachine>>
     */
    private function resolveRoleTargets(
        AutomationWorkflowVersion $version,
        array $targetSet,
        User $user,
    ): array {
        $fanOutRoles = $version->steps
            ->where('fan_out', true)
            ->pluck('target_role')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $joinRoles = $version->steps
            ->filter(fn (AutomationWorkflowVersionStep $step) => ! $step->fan_out
                && is_array($step->join_on)
                && $step->join_on !== [])
            ->pluck('target_role')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $resolved = [];
        foreach ($targetSet as $role => $vmIds) {
            if (! is_string($role) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $role) !== 1) {
                $this->fail("Target set role '{$role}' is not a valid role name.");
            }
            if (! is_array($vmIds) || $vmIds === [] || ! array_is_list($vmIds)) {
                $this->fail("Target set role '{$role}' must be a non-empty list of VM IDs.");
            }
            if (count($vmIds) !== 1
                && ! in_array($role, $fanOutRoles, true)
                && ! in_array($role, $joinRoles, true)) {
                $this->fail("Target set role '{$role}' must contain exactly one VM because no step fans out over it or joins it.");
            }
            $vms = [];
            foreach ($vmIds as $vmId) {
                $vm = VirtualMachine::query()->with(['group.members', 'cloudAccount'])->find((int) $vmId);
                if (! $vm) {
                    $this->fail("Target set role '{$role}' references an unknown VM {$vmId}.");
                }
                $this->validateTargetVm($vm, $user);
                $vms[] = $vm;
            }
            $resolved[$role] = $vms;
        }

        return $resolved;
    }

    /**
     * @param  array<string, array<int, VirtualMachine>>  $roleVms
     * @param  array<int, string>  $provisionedRoles
     * @return array<string, ?VirtualMachine>
     */
    private function resolveStepTargets(
        AutomationWorkflowVersion $version,
        VirtualMachine $selectedVm,
        array $roleVms,
        array $provisionedRoles = [],
    ): array {
        $targets = [];
        foreach ($version->steps as $step) {
            if ($step->fan_out) {
                $vms = $roleVms[$step->target_role] ?? null;
                if (! $vms && ! in_array($step->target_role, $provisionedRoles, true)) {
                    $this->fail("Fan-out step '{$step->step_key}' targets role '{$step->target_role}' which is absent from the target set.");
                }
                foreach ($vms ?? [] as $vm) {
                    if ($step->blueprintVersion?->blueprint?->provider !== $vm->provider) {
                        $this->fail("Workflow step '{$step->step_key}' is not compatible with the provider of target VM '{$vm->name}'.");
                    }
                }
                $targets[$step->step_key] = null;

                continue;
            }

            $vms = $step->target_role ? ($roleVms[$step->target_role] ?? null) : null;
            $target = $step->target_role ? ($vms[0] ?? null) : $selectedVm;
            if (! $target && ! in_array($step->target_role, $provisionedRoles, true)) {
                $this->fail("Workflow step '{$step->step_key}' targets role '{$step->target_role}' which is absent from the target set.");
            }
            if ($target && $step->blueprintVersion?->blueprint?->provider !== $target->provider) {
                $this->fail("Workflow step '{$step->step_key}' is not compatible with the provider of its target VM '{$target->name}'.");
            }
            $targets[$step->step_key] = $target;
        }

        return $targets;
    }

    /**
     * @return array<int, VirtualMachine>
     */
    public function fanOutVms(AutomationStepRun $parent): array
    {
        $parent->loadMissing(['run', 'versionStep']);
        $role = $parent->versionStep->target_role;
        $vmIds = $parent->run->target_set[$role] ?? null;
        if (! is_array($vmIds) || $vmIds === []) {
            $this->fail("Fan-out step '{$parent->versionStep->step_key}' has no VMs for role '{$role}'.");
        }
        $vms = VirtualMachine::query()->findMany(array_map('intval', $vmIds))->keyBy('id');
        $ordered = [];
        foreach ($vmIds as $vmId) {
            $vm = $vms->get((int) $vmId);
            if (! $vm) {
                $this->fail("Fan-out step '{$parent->versionStep->step_key}' references an unknown VM {$vmId}.");
            }
            $ordered[] = $vm;
        }

        return $ordered;
    }

    public function ensureFanOutChildren(AutomationStepRun $parent): AutomationStepRun
    {
        $vms = $this->fanOutVms($parent);

        return DB::transaction(function () use ($parent, $vms): AutomationStepRun {
            $locked = AutomationStepRun::query()->lockForUpdate()->findOrFail($parent->id);
            if ($locked->childStepRuns()->exists()) {
                return $locked->fresh(['childStepRuns.nodeVm', 'childStepRuns.versionStep']);
            }
            foreach ($vms as $index => $vm) {
                $locked->childStepRuns()->create([
                    'automation_run_id' => $locked->automation_run_id,
                    'automation_workflow_version_step_id' => $locked->automation_workflow_version_step_id,
                    'sequence' => $locked->sequence,
                    'status' => AutomationStepRun::PENDING,
                    'node_vm_id' => $vm->id,
                    'parent_step_run_id' => $locked->id,
                    'sequence_in_fanout' => $index,
                ]);
            }

            return $locked->fresh(['childStepRuns.nodeVm', 'childStepRuns.versionStep']);
        });
    }

    public function markFanOutParentRunning(AutomationStepRun $parent): AutomationStepRun
    {
        return DB::transaction(function () use ($parent): AutomationStepRun {
            $locked = AutomationStepRun::query()->lockForUpdate()->findOrFail($parent->id);
            if ($locked->status !== AutomationStepRun::PENDING) {
                return $locked->fresh(['run', 'versionStep']);
            }
            $locked->update(['status' => AutomationStepRun::RUNNING, 'started_at' => now()]);
            $run = $locked->run()->lockForUpdate()->firstOrFail();
            $run->update(['status' => AutomationRun::RUNNING, 'started_at' => $run->started_at ?? now()]);
            $this->updateContext($run, $locked, ['status' => AutomationStepRun::RUNNING]);

            return $locked->fresh(['run', 'versionStep']);
        });
    }

    public function succeedFanOutParent(AutomationStepRun $parent): AutomationStepRun
    {
        return DB::transaction(function () use ($parent): AutomationStepRun {
            $locked = AutomationStepRun::query()->lockForUpdate()->findOrFail($parent->id);
            if ($locked->status === AutomationStepRun::SUCCEEDED) {
                return $locked->fresh(['run', 'versionStep']);
            }
            $children = $locked->childStepRuns()->with('nodeVm')->orderBy('sequence_in_fanout')->get();
            $nodes = $children->map(fn (AutomationStepRun $child) => [
                'virtual_machine_id' => $child->node_vm_id,
                'external_id' => $child->nodeVm?->external_id,
                'status' => $child->status,
                'outputs' => $child->outputs,
            ])->all();
            $locked->update([
                'status' => AutomationStepRun::SUCCEEDED,
                'verification_status' => 'passed',
                'verification_results' => [
                    'fan_out' => true,
                    'node_count' => $children->count(),
                    'succeeded_nodes' => $children->where('status', AutomationStepRun::SUCCEEDED)->count(),
                    'nodes' => $nodes,
                ],
                'failure_class' => null,
                'retryable' => false,
                'completed_at' => now(),
                'error' => null,
            ]);
            $run = $locked->run()->lockForUpdate()->firstOrFail();
            $this->updateContext($run, $locked, [
                'status' => AutomationStepRun::SUCCEEDED,
                'verification_status' => 'passed',
                'fan_out_nodes' => $nodes,
                'failure_class' => null,
                'retryable' => false,
                'error' => null,
            ]);
            $hasRemaining = $run->stepRuns()
                ->whereNull('parent_step_run_id')
                ->whereKeyNot($locked->id)
                ->whereNotIn('status', [AutomationStepRun::SUCCEEDED, AutomationStepRun::SKIPPED])
                ->exists();
            $run->update([
                'status' => $hasRemaining ? AutomationRun::RUNNING : AutomationRun::SUCCEEDED,
                'completed_at' => $hasRemaining ? null : now(),
                'error' => null,
            ]);
            Audit::record('automation_workflow.fanout_succeeded', $locked, null, [
                'automation_run_id' => $run->id,
                'node_count' => $children->count(),
            ]);
            if (! $hasRemaining) {
                Audit::record('automation_workflow.run_succeeded', $run, null, [
                    'automation_workflow_version_id' => $run->automation_workflow_version_id,
                    'step_count' => $run->stepRuns()->whereNull('parent_step_run_id')->count(),
                ]);
            }

            return $locked->fresh(['run', 'versionStep']);
        });
    }

    public function failFanOutParent(AutomationStepRun $parent, AutomationStepRun $failedChild): AutomationStepRun
    {
        return DB::transaction(function () use ($parent, $failedChild): AutomationStepRun {
            $locked = AutomationStepRun::query()->lockForUpdate()->findOrFail($parent->id);
            if (in_array($locked->status, [AutomationStepRun::SUCCEEDED, AutomationStepRun::FAILED], true)) {
                return $locked->fresh(['run', 'versionStep']);
            }
            $error = $failedChild->error ?: "Fan-out node {$failedChild->sequence_in_fanout} failed.";
            $locked->update([
                'status' => AutomationStepRun::FAILED,
                'verification_status' => 'failed',
                'verification_results' => [
                    'fan_out' => true,
                    'failed_node' => $failedChild->sequence_in_fanout,
                    'failed_virtual_machine_id' => $failedChild->node_vm_id,
                ],
                'failure_class' => $failedChild->failure_class,
                'retryable' => false,
                'completed_at' => now(),
                'error' => $error,
            ]);
            $run = $locked->run()->lockForUpdate()->firstOrFail();
            $run->update(['status' => AutomationRun::FAILED, 'completed_at' => now(), 'error' => $error]);
            $this->updateContext($run, $locked, [
                'status' => AutomationStepRun::FAILED,
                'verification_status' => 'failed',
                'failure_class' => $failedChild->failure_class,
                'retryable' => false,
                'error' => $error,
            ]);
            Audit::record('automation_workflow.run_failed', $run, null, [
                'automation_run_id' => $run->id,
                'automation_workflow_version_step_id' => $locked->automation_workflow_version_step_id,
                'status' => AutomationRun::FAILED,
                'reason' => 'fan_out',
            ]);

            return $locked->fresh(['run', 'versionStep']);
        });
    }

    public function failFanOutChild(
        AutomationStepRun $parent,
        AutomationStepRun $child,
        Throwable|string $failure,
    ): AutomationStepRun {
        $message = $failure instanceof ValidationException
            ? implode(' ', collect($failure->errors())->flatten()->all())
            : ($failure instanceof Throwable ? $failure->getMessage() : $failure);
        $message = str($message ?: 'Fan-out node orchestration failed.')->limit(2000)->toString();

        return DB::transaction(function () use ($parent, $child, $message): AutomationStepRun {
            $locked = AutomationStepRun::query()->lockForUpdate()->findOrFail($child->id);
            if (in_array($locked->status, [AutomationStepRun::SUCCEEDED, AutomationStepRun::FAILED, AutomationStepRun::CANCELLED], true)) {
                return $locked->fresh(['run', 'versionStep']);
            }
            $locked->update([
                'status' => AutomationStepRun::FAILED,
                'verification_status' => 'failed',
                'verification_results' => ['orchestration' => 'failed'],
                'failure_class' => 'definition',
                'retryable' => false,
                'completed_at' => now(),
                'error' => $message,
            ]);
            Audit::record('automation_workflow.fanout_child_failed', $locked, null, [
                'automation_run_id' => $locked->automation_run_id,
                'parent_step_run_id' => $parent->id,
                'sequence_in_fanout' => $locked->sequence_in_fanout,
                'reason' => 'orchestration',
            ]);

            return $locked->fresh(['run', 'versionStep']);
        });
    }

    public function evaluateCondition(AutomationStepRun $stepRun): ?array
    {
        $stepRun->loadMissing(['run.stepRuns.versionStep', 'versionStep']);
        $condition = $stepRun->versionStep->condition;
        if ($condition === null) {
            return null;
        }
        if (is_array($stepRun->condition_result)) {
            return $stepRun->condition_result;
        }
        if ($stepRun->status !== AutomationStepRun::PENDING) {
            $this->fail("Workflow step condition cannot be evaluated while the step is {$stepRun->status}.");
        }
        foreach ($stepRun->run->stepRuns->where('sequence', '<', $stepRun->sequence)->whereNull('parent_step_run_id') as $predecessor) {
            if (! in_array($predecessor->status, [AutomationStepRun::SUCCEEDED, AutomationStepRun::SKIPPED], true)) {
                $this->fail("Workflow step '{$stepRun->versionStep->step_key}' condition is waiting for '{$predecessor->versionStep->step_key}'.");
            }
        }

        $actual = $this->resolveValue($condition['source'], $stepRun->run, $stepRun);
        $expected = $condition['value'];
        $matches = match ($condition['operator']) {
            'equals' => $actual === $expected,
            'not_equals' => $actual !== $expected,
            'in' => in_array($actual, $expected, true),
            'not_in' => ! in_array($actual, $expected, true),
            default => $this->fail('Workflow step condition has an unsupported operator.'),
        };
        $result = [
            'source' => $condition['source'],
            'operator' => $condition['operator'],
            'expected' => $expected,
            'actual' => $actual,
            'result' => $matches,
            'evaluated_at' => now()->toISOString(),
        ];

        return DB::transaction(function () use ($stepRun, $result): array {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            if (is_array($lockedStep->condition_result)) {
                return $lockedStep->condition_result;
            }
            if ($lockedStep->status !== AutomationStepRun::PENDING) {
                $this->fail('Workflow step state changed while its condition was being evaluated.');
            }
            $lockedStep->update(['condition_result' => $result]);
            $this->updateContext($lockedStep->run()->lockForUpdate()->firstOrFail(), $lockedStep, [
                'condition_result' => $result,
            ]);
            Audit::record('automation_workflow.condition_evaluated', $lockedStep, null, [
                'automation_run_id' => $lockedStep->automation_run_id,
                'source' => $result['source'],
                'operator' => $result['operator'],
                'result' => $result['result'],
            ]);

            return $result;
        });
    }

    public function skipStep(AutomationStepRun $stepRun): AutomationStepRun
    {
        return DB::transaction(function () use ($stepRun): AutomationStepRun {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            if ($lockedStep->status === AutomationStepRun::SKIPPED) {
                return $lockedStep->fresh(['run', 'versionStep']);
            }
            if ($lockedStep->status !== AutomationStepRun::PENDING
                || ! is_array($lockedStep->condition_result)
                || ($lockedStep->condition_result['result'] ?? null) !== false) {
                $this->fail('Only a pending Workflow step with a false condition can be skipped.');
            }
            $lockedStep->update([
                'status' => AutomationStepRun::SKIPPED,
                'verification_status' => 'not_applicable',
                'verification_results' => ['condition' => 'false', 'job_created' => false],
                'started_at' => now(),
                'completed_at' => now(),
                'error' => null,
            ]);
            $run = $lockedStep->run()->lockForUpdate()->firstOrFail();
            $this->updateContext($run, $lockedStep, [
                'status' => AutomationStepRun::SKIPPED,
                'condition_result' => $lockedStep->condition_result,
                'verification_status' => 'not_applicable',
                'error' => null,
            ]);
            $hasRemaining = $run->stepRuns()
                ->whereNull('parent_step_run_id')
                ->whereKeyNot($lockedStep->id)
                ->whereNotIn('status', [AutomationStepRun::SUCCEEDED, AutomationStepRun::SKIPPED])
                ->exists();
            $run->update([
                'status' => $hasRemaining ? AutomationRun::RUNNING : AutomationRun::SUCCEEDED,
                'started_at' => $run->started_at ?? now(),
                'completed_at' => $hasRemaining ? null : now(),
                'error' => null,
            ]);
            Audit::record('automation_workflow.step_skipped', $lockedStep, null, [
                'automation_run_id' => $run->id,
                'condition_result' => $lockedStep->condition_result,
            ]);
            if (! $hasRemaining) {
                Audit::record('automation_workflow.run_succeeded', $run, null, [
                    'automation_workflow_version_id' => $run->automation_workflow_version_id,
                    'step_count' => $run->stepRuns()->count(),
                    'skipped_step_count' => $run->stepRuns()->where('status', AutomationStepRun::SKIPPED)->count(),
                ]);
            }

            return $lockedStep->fresh(['run', 'versionStep']);
        });
    }

    public function resolveStepInputs(AutomationStepRun $stepRun): array
    {
        $stepRun->loadMissing(['run.stepRuns.versionStep', 'versionStep.blueprintVersion']);
        if ($this->hasResolvedInputs($stepRun)) {
            return $stepRun->resolved_inputs;
        }
        if ($stepRun->status !== AutomationStepRun::PENDING) {
            $this->fail("Workflow step inputs cannot be resolved while the step is {$stepRun->status}.");
        }

        $run = $stepRun->run;
        foreach ($run->stepRuns->where('sequence', '<', $stepRun->sequence)->whereNull('parent_step_run_id') as $predecessor) {
            if (! in_array($predecessor->status, [AutomationStepRun::SUCCEEDED, AutomationStepRun::SKIPPED], true)) {
                $this->fail("Workflow step '{$stepRun->versionStep->step_key}' is waiting for '{$predecessor->versionStep->step_key}'.");
            }
        }
        foreach ($stepRun->versionStep->join_on ?? [] as $joinedKey) {
            $joined = $run->stepRuns->first(
                fn (AutomationStepRun $candidate) => $candidate->parent_step_run_id === null
                    && $candidate->versionStep->step_key === $joinedKey,
            );
            if (! $joined || $joined->status !== AutomationStepRun::SUCCEEDED) {
                $this->fail("Workflow step '{$stepRun->versionStep->step_key}' is waiting for joined fan-out step '{$joinedKey}'.");
            }
        }
        $mapping = $stepRun->versionStep->input_mapping ?? [];
        $resolvedMapping = [];
        foreach ($mapping as $target => $value) {
            $resolvedMapping[$target] = $this->resolveValue($value, $run, $stepRun);
        }
        $aggregateInputs = $stepRun->versionStep->aggregate_inputs ?? [];
        $resolvedAggregate = [];
        foreach ($aggregateInputs as $target => $spec) {
            $resolvedAggregate[$target] = $this->resolveAggregateValue($spec['source'] ?? null, $run, $stepRun);
        }
        $blueprintVersion = $stepRun->versionStep->blueprintVersion;
        $resolvedInputs = $this->contracts->validateInputs([
            ...($blueprintVersion->defaults ?? []),
            ...$resolvedMapping,
            ...$resolvedAggregate,
        ], $blueprintVersion->schema);

        return DB::transaction(function () use ($stepRun, $resolvedInputs): array {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            if ($this->hasResolvedInputs($lockedStep)) {
                return $lockedStep->resolved_inputs;
            }
            if ($lockedStep->status !== AutomationStepRun::PENDING) {
                $this->fail('Workflow step state changed while its inputs were being resolved.');
            }
            $lockedStep->update([
                'status' => AutomationStepRun::READY,
                'resolved_inputs' => $resolvedInputs,
                'error' => null,
            ]);
            $this->updateContext($lockedStep->run()->lockForUpdate()->firstOrFail(), $lockedStep, [
                'status' => AutomationStepRun::READY,
                'resolved_inputs' => $resolvedInputs,
                'error' => null,
            ]);

            return $resolvedInputs;
        });
    }

    public function linkJob(AutomationStepRun $stepRun, ProvisioningJob $job): AutomationStepRun
    {
        $stepRun->loadMissing(['run', 'versionStep.blueprintVersion', 'nodeVm']);
        $job->loadMissing('requestSnapshot');
        if ($stepRun->status !== AutomationStepRun::READY) {
            $this->fail('A Workflow step job can be linked only after its inputs are resolved.');
        }
        $targetVmId = $stepRun->node_vm_id ?? $stepRun->run->virtual_machine_id;
        if ($job->virtual_machine_id !== $targetVmId
            || $job->action !== BlueprintExecutionService::ACTION
            || (int) ($job->request['blueprint_version_id'] ?? 0) !== $stepRun->versionStep->blueprint_version_id) {
            $this->fail('The Blueprint job does not match this Workflow step and target.');
        }
        if (! $job->requestSnapshot) {
            $this->fail('The Blueprint job has no immutable request snapshot.');
        }
        if ($job->requestSnapshot->blueprint_version_id !== null && (int) ($job->request['automation_step_run_id'] ?? 0) !== (int) $stepRun->id) {
            $this->fail('This governed Blueprint execution was requested by a different Workflow step.');
        }
        $snapshottedInputs = $job->requestSnapshot->request_params['blueprint_inputs'] ?? null;
        if (! is_array($snapshottedInputs)
            || $this->canonicalize($snapshottedInputs) !== $this->canonicalize($stepRun->resolved_inputs)) {
            $this->fail('The Blueprint job snapshot inputs do not match the resolved Workflow step inputs.');
        }

        [$stepStatus, $runStatus] = match ($job->status) {
            JobStatus::PendingApproval => [AutomationStepRun::WAITING_APPROVAL, AutomationRun::WAITING_APPROVAL],
            JobStatus::PendingRelease => [AutomationStepRun::WAITING_RELEASE, AutomationRun::WAITING_RELEASE],
            JobStatus::Running => [AutomationStepRun::RUNNING, AutomationRun::RUNNING],
            default => [AutomationStepRun::QUEUED, AutomationRun::RUNNING],
        };

        return DB::transaction(function () use ($stepRun, $job, $stepStatus, $runStatus): AutomationStepRun {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            if ($lockedStep->status !== AutomationStepRun::READY || $lockedStep->provisioning_job_id) {
                $this->fail('The Workflow step state changed before its Blueprint job could be linked.');
            }
            $attemptNumber = $lockedStep->attempt_count + 1;
            $lockedStep->attempts()->create([
                'attempt' => $attemptNumber,
                'provisioning_job_id' => $job->id,
                'request_snapshot_id' => $job->requestSnapshot->id,
                'status' => $job->status->value,
                'scheduled_at' => in_array($job->status, [JobStatus::PendingApproval, JobStatus::PendingRelease], true)
                    ? null
                    : ($job->created_at ?? now()),
                'started_at' => $job->started_at,
            ]);
            $lockedStep->update([
                'provisioning_job_id' => $job->id,
                'request_snapshot_id' => $job->requestSnapshot->id,
                'status' => $stepStatus,
                'attempt_count' => $attemptNumber,
                'next_attempt_at' => null,
                'failure_class' => null,
                'retryable' => false,
                'completed_at' => null,
                'error' => null,
                'started_at' => $job->started_at,
            ]);
            $run = $lockedStep->run()->lockForUpdate()->firstOrFail();
            $run->update([
                'status' => $runStatus,
                'started_at' => $run->started_at ?? now(),
            ]);
            $this->updateContext($run, $lockedStep, [
                'status' => $stepStatus,
                'provisioning_job_id' => $job->id,
                'request_snapshot_id' => $job->requestSnapshot->id,
                'attempt_count' => $attemptNumber,
                'failure_class' => null,
                'retryable' => false,
                'next_attempt_at' => null,
                'error' => null,
            ]);

            return $lockedStep->fresh(['run', 'versionStep', 'provisioningJob', 'requestSnapshot', 'attempts']);
        });
    }

    public function synchronizeJob(AutomationStepRun $stepRun): AutomationStepRun
    {
        $stepRun->loadMissing(['run', 'versionStep.blueprintVersion', 'provisioningJob']);
        $job = $stepRun->provisioningJob;
        if (! $job) {
            $this->fail('The Workflow step has no linked Blueprint job.');
        }

        return match ($job->status) {
            JobStatus::Succeeded => $this->synchronizeSuccess($stepRun, $job),
            JobStatus::Failed, JobStatus::Rejected => $this->recordFailure($stepRun, $job, AutomationStepRun::FAILED),
            JobStatus::Cancelled => $this->recordFailure($stepRun, $job, AutomationStepRun::CANCELLED),
            JobStatus::PendingApproval => $this->recordProgress($stepRun, AutomationStepRun::WAITING_APPROVAL, AutomationRun::WAITING_APPROVAL),
            JobStatus::PendingRelease => $this->recordProgress($stepRun, AutomationStepRun::WAITING_RELEASE, AutomationRun::WAITING_RELEASE),
            JobStatus::Running => $this->recordProgress($stepRun, AutomationStepRun::RUNNING, AutomationRun::RUNNING),
            JobStatus::Queued => $this->recordProgress($stepRun, AutomationStepRun::QUEUED, AutomationRun::RUNNING),
        };
    }

    public function failStep(AutomationStepRun $stepRun, Throwable|string $failure): AutomationStepRun
    {
        $message = $failure instanceof ValidationException
            ? implode(' ', collect($failure->errors())->flatten()->all())
            : ($failure instanceof Throwable ? $failure->getMessage() : $failure);
        $message = str($message ?: 'Workflow step orchestration failed.')->limit(2000)->toString();

        return DB::transaction(function () use ($stepRun, $message): AutomationStepRun {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $run = $lockedStep->run()->lockForUpdate()->firstOrFail();
            if (in_array($run->status, [AutomationRun::SUCCEEDED, AutomationRun::FAILED, AutomationRun::CANCELLED], true)
                || ! in_array($lockedStep->status, [AutomationStepRun::PENDING, AutomationStepRun::READY], true)) {
                return $lockedStep->fresh(['run', 'versionStep', 'provisioningJob']);
            }
            $lockedStep->update([
                'status' => AutomationStepRun::FAILED,
                'verification_status' => 'failed',
                'verification_results' => ['orchestration' => 'failed'],
                'failure_class' => 'definition',
                'retryable' => false,
                'completed_at' => now(),
                'error' => $message,
            ]);
            $run->update([
                'status' => AutomationRun::FAILED,
                'completed_at' => now(),
                'error' => $message,
            ]);
            $this->updateContext($run, $lockedStep, [
                'status' => AutomationStepRun::FAILED,
                'verification_status' => 'failed',
                'failure_class' => 'definition',
                'retryable' => false,
                'error' => $message,
            ]);
            Audit::record('automation_workflow.run_failed', $run, null, [
                'automation_workflow_version_step_id' => $lockedStep->automation_workflow_version_step_id,
                'status' => AutomationRun::FAILED,
                'reason' => 'orchestration',
            ]);

            return $lockedStep->fresh(['run', 'versionStep', 'provisioningJob']);
        });
    }

    private function synchronizeSuccess(AutomationStepRun $stepRun, ProvisioningJob $job): AutomationStepRun
    {
        try {
            return $this->recordSuccess($stepRun, $job);
        } catch (ValidationException $exception) {
            $this->recordOutputFailure($stepRun, $job, $exception);

            throw $exception;
        }
    }

    private function recordSuccess(AutomationStepRun $stepRun, ProvisioningJob $job): AutomationStepRun
    {
        $outputs = $this->contracts->validate(
            is_array($job->result['blueprint_outputs'] ?? null) ? $job->result['blueprint_outputs'] : [],
            $stepRun->versionStep->blueprintVersion->output_schema,
        );

        return DB::transaction(function () use ($stepRun, $job, $outputs): AutomationStepRun {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $lockedStep->update([
                'status' => AutomationStepRun::SUCCEEDED,
                'outputs' => $outputs,
                'verification_status' => 'passed',
                'verification_results' => ['job_status' => 'succeeded', 'output_contract' => 'passed'],
                'completed_at' => $job->finished_at ?? now(),
                'failure_class' => null,
                'retryable' => false,
                'error' => null,
            ]);
            $this->updateAttempt($lockedStep, $job, [
                'status' => JobStatus::Succeeded->value,
                'failure_class' => null,
                'retryable' => false,
                'decision_reason' => 'Blueprint execution and output contract succeeded.',
                'started_at' => $job->started_at,
                'completed_at' => $job->finished_at ?? now(),
            ]);
            $run = $lockedStep->run()->lockForUpdate()->firstOrFail();
            $this->updateContext($run, $lockedStep, [
                'status' => AutomationStepRun::SUCCEEDED,
                'outputs' => $outputs,
                'verification_status' => 'passed',
                'failure_class' => null,
                'retryable' => false,
                'error' => null,
            ]);
            $hasRemaining = $run->stepRuns()
                ->whereNull('parent_step_run_id')
                ->whereKeyNot($lockedStep->id)
                ->whereNotIn('status', [AutomationStepRun::SUCCEEDED, AutomationStepRun::SKIPPED])
                ->exists();
            $run->update([
                'status' => $hasRemaining ? AutomationRun::RUNNING : AutomationRun::SUCCEEDED,
                'completed_at' => $hasRemaining ? null : now(),
                'error' => null,
            ]);
            if (! $hasRemaining) {
                Audit::record('automation_workflow.run_succeeded', $run, null, [
                    'automation_workflow_version_id' => $run->automation_workflow_version_id,
                    'step_count' => $run->stepRuns()->count(),
                ]);
            }

            return $lockedStep->fresh(['run', 'versionStep', 'provisioningJob']);
        });
    }

    private function recordFailure(
        AutomationStepRun $stepRun,
        ProvisioningJob $job,
        string $stepStatus,
    ): AutomationStepRun {
        $classification = $this->failures->classify($job);

        return DB::transaction(function () use ($stepRun, $job, $stepStatus, $classification): AutomationStepRun {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $error = $job->error ?: "Blueprint job {$job->status->value}.";
            $lockedStep->loadMissing('versionStep');
            $maxAttempts = $this->maxAttempts($lockedStep);
            $willRetry = $stepStatus !== AutomationStepRun::CANCELLED
                && $classification['retryable']
                && $lockedStep->attempt_count < $maxAttempts;
            $backoff = (int) ($lockedStep->versionStep->retry_policy['backoff_seconds'] ?? 0);
            $nextAttemptAt = $willRetry && $backoff > 0 ? now()->addSeconds($backoff) : null;
            $nextStatus = $willRetry
                ? ($nextAttemptAt ? AutomationStepRun::RETRY_WAIT : AutomationStepRun::READY)
                : $stepStatus;

            $this->updateAttempt($lockedStep, $job, [
                'status' => $job->status->value,
                'failure_class' => $classification['class'],
                'retryable' => $classification['retryable'],
                'decision_reason' => $willRetry
                    ? "Automatic retry {$lockedStep->attempt_count} of {$maxAttempts} failed; the next attempt was scheduled."
                    : $classification['reason'],
                'started_at' => $job->started_at,
                'completed_at' => $job->finished_at ?? now(),
            ]);
            $lockedStep->update([
                'provisioning_job_id' => $willRetry ? null : $job->id,
                'request_snapshot_id' => $willRetry ? null : $lockedStep->request_snapshot_id,
                'status' => $nextStatus,
                'verification_status' => 'failed',
                'verification_results' => ['job_status' => $job->status->value],
                'failure_class' => $classification['class'],
                'retryable' => $classification['retryable'],
                'next_attempt_at' => $nextAttemptAt,
                'completed_at' => $willRetry ? null : ($job->finished_at ?? now()),
                'error' => $error,
            ]);
            $run = $lockedStep->run()->lockForUpdate()->firstOrFail();
            $runStatus = $willRetry
                ? AutomationRun::RUNNING
                : ($stepStatus === AutomationStepRun::CANCELLED
                ? AutomationRun::CANCELLED
                : AutomationRun::FAILED);
            $run->update([
                'status' => $runStatus,
                'completed_at' => $willRetry ? null : now(),
                'error' => $willRetry ? null : $error,
            ]);
            if (! $willRetry && $lockedStep->parent_step_run_id && app(BlueprintExecutionReleaseService::class)->governed($job)) {
                DB::afterCommit(fn () => $this->cancelUnstartedGovernedSiblings($lockedStep, $error));
            }
            $this->updateContext($run, $lockedStep, [
                'status' => $nextStatus,
                'verification_status' => 'failed',
                'provisioning_job_id' => $willRetry ? null : $job->id,
                'request_snapshot_id' => $willRetry ? null : $lockedStep->request_snapshot_id,
                'attempt_count' => $lockedStep->attempt_count,
                'failure_class' => $classification['class'],
                'retryable' => $classification['retryable'],
                'next_attempt_at' => $nextAttemptAt?->toISOString(),
                'error' => $error,
            ]);
            Audit::record($willRetry ? 'automation_workflow.step_retry_scheduled' : 'automation_workflow.run_failed', $willRetry ? $lockedStep : $run, null, [
                'automation_run_id' => $run->id,
                'automation_workflow_version_step_id' => $lockedStep->automation_workflow_version_step_id,
                'provisioning_job_id' => $job->id,
                'status' => $runStatus,
                'failure_class' => $classification['class'],
                'attempt' => $lockedStep->attempt_count,
                'max_attempts' => $maxAttempts,
                'next_attempt_at' => $nextAttemptAt?->toISOString(),
            ]);

            return $lockedStep->fresh(['run', 'versionStep', 'provisioningJob', 'attempts']);
        });
    }

    private function cancelUnstartedGovernedSiblings(AutomationStepRun $failed, string $reason): void
    {
        $siblings = AutomationStepRun::query()->where('parent_step_run_id', $failed->parent_step_run_id)
            ->whereKeyNot($failed->id)->with('provisioningJob.requestSnapshot')->get();
        foreach ($siblings as $sibling) {
            $job = $sibling->provisioningJob;
            if (! $job || ! app(BlueprintExecutionReleaseService::class)->governed($job)) {
                continue;
            }
            DB::transaction(function () use ($sibling, $job, $reason) {
                $locked = ProvisioningJob::query()->lockForUpdate()->findOrFail($job->id);
                if (! in_array($locked->status, [JobStatus::PendingApproval, JobStatus::PendingRelease, JobStatus::Queued], true)) {
                    return;
                }
                $message = 'Fan-out stopped before this target executed: '.$reason;
                $locked->update(['status' => JobStatus::Cancelled, 'error' => $message, 'finished_at' => now()]);
                $locked->events()->create(['phase' => 'cancelled', 'level' => 'warning', 'message' => $message, 'progress' => 100, 'created_at' => now()]);
                $sibling->update(['status' => AutomationStepRun::CANCELLED, 'error' => $message, 'retryable' => false, 'completed_at' => now()]);
                $this->updateAttempt($sibling, $locked, ['status' => JobStatus::Cancelled->value, 'retryable' => false, 'decision_reason' => $message, 'completed_at' => now()]);
                Audit::record('automation_workflow.governed_sibling_cancelled', $sibling, null, ['job_id' => $locked->id]);
            });
        }
    }

    private function recordOutputFailure(
        AutomationStepRun $stepRun,
        ProvisioningJob $job,
        ValidationException $exception,
    ): void {
        DB::transaction(function () use ($stepRun, $job, $exception): void {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $error = implode(' ', $exception->errors()['blueprint_outputs'] ?? [$exception->getMessage()]);
            $lockedStep->update([
                'status' => AutomationStepRun::FAILED,
                'verification_status' => 'failed',
                'verification_results' => ['job_status' => 'succeeded', 'output_contract' => 'failed'],
                'failure_class' => 'output_contract',
                'retryable' => false,
                'completed_at' => now(),
                'error' => $error,
            ]);
            $this->updateAttempt($lockedStep, $job, [
                'status' => 'failed',
                'failure_class' => 'output_contract',
                'retryable' => false,
                'decision_reason' => 'The Blueprint job succeeded but its declared output contract failed.',
                'started_at' => $job->started_at,
                'completed_at' => now(),
            ]);
            $run = $lockedStep->run()->lockForUpdate()->firstOrFail();
            $run->update(['status' => AutomationRun::FAILED, 'completed_at' => now(), 'error' => $error]);
            $this->updateContext($run, $lockedStep, [
                'status' => AutomationStepRun::FAILED,
                'verification_status' => 'failed',
                'failure_class' => 'output_contract',
                'retryable' => false,
                'error' => $error,
            ]);
            Audit::record('automation_workflow.run_failed', $run, null, [
                'automation_workflow_version_step_id' => $lockedStep->automation_workflow_version_step_id,
                'provisioning_job_id' => $job->id,
                'status' => AutomationRun::FAILED,
                'reason' => 'output_contract',
            ]);
        });
    }

    private function recordProgress(
        AutomationStepRun $stepRun,
        string $stepStatus,
        string $runStatus,
    ): AutomationStepRun {
        return DB::transaction(function () use ($stepRun, $stepStatus, $runStatus): AutomationStepRun {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $lockedStep->update(['status' => $stepStatus]);
            if ($lockedStep->provisioning_job_id) {
                $job = $lockedStep->provisioningJob()->firstOrFail();
                $attemptChanges = [
                    'status' => match ($stepStatus) {
                        AutomationStepRun::WAITING_APPROVAL => JobStatus::PendingApproval->value,
                        AutomationStepRun::WAITING_RELEASE => JobStatus::PendingRelease->value,
                        AutomationStepRun::RUNNING => JobStatus::Running->value,
                        default => JobStatus::Queued->value,
                    },
                    'started_at' => $job->started_at,
                ];
                if ($stepStatus === AutomationStepRun::QUEUED) {
                    $attempt = $lockedStep->attempts()
                        ->where('provisioning_job_id', $job->id)
                        ->first();
                    if (! $attempt?->scheduled_at) {
                        $attemptChanges['scheduled_at'] = $job->approved_at ?? now();
                    }
                }
                $this->updateAttempt($lockedStep, $job, $attemptChanges);
            }
            $run = $lockedStep->run()->lockForUpdate()->firstOrFail();
            $run->update(['status' => $runStatus, 'started_at' => $run->started_at ?? now()]);
            $this->updateContext($run, $lockedStep, ['status' => $stepStatus]);

            return $lockedStep->fresh(['run', 'versionStep', 'provisioningJob']);
        });
    }

    public function releaseDueRetry(AutomationStepRun $stepRun): AutomationStepRun
    {
        return DB::transaction(function () use ($stepRun): AutomationStepRun {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            if ($lockedStep->status !== AutomationStepRun::RETRY_WAIT) {
                return $lockedStep->fresh(['run', 'versionStep']);
            }
            if ($lockedStep->next_attempt_at?->isFuture()) {
                return $lockedStep->fresh(['run', 'versionStep']);
            }
            $lockedStep->update(['status' => AutomationStepRun::READY, 'next_attempt_at' => null]);
            $run = $lockedStep->run()->lockForUpdate()->firstOrFail();
            $this->updateContext($run, $lockedStep, [
                'status' => AutomationStepRun::READY,
                'next_attempt_at' => null,
            ]);

            return $lockedStep->fresh(['run', 'versionStep']);
        });
    }

    public function canRetry(AutomationStepRun $stepRun): bool
    {
        return $stepRun->status === AutomationStepRun::FAILED
            && in_array($stepRun->failure_class, ['terminal_execution', 'transient_worker', 'transient_provider', 'timeout', 'output_contract'], true)
            && $stepRun->attempt_count < $this->maxAttempts($stepRun);
    }

    public function retry(AutomationStepRun $stepRun, User $user, string $reason): AutomationStepRun
    {
        $reason = trim($reason);

        return DB::transaction(function () use ($stepRun, $user, $reason): AutomationStepRun {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $lockedStep->loadMissing('versionStep');
            if (! $this->canRetry($lockedStep)) {
                $this->fail('This Workflow step is not eligible for another immutable retry attempt.');
            }
            $run = $lockedStep->run()->lockForUpdate()->firstOrFail();
            if ($run->status !== AutomationRun::FAILED) {
                $this->fail('Only a failed Workflow run can be retried manually.');
            }
            $lockedStep->update([
                'provisioning_job_id' => null,
                'request_snapshot_id' => null,
                'status' => AutomationStepRun::READY,
                'next_attempt_at' => null,
                'completed_at' => null,
                'error' => null,
            ]);
            $run->update([
                'status' => AutomationRun::RUNNING,
                'completed_at' => null,
                'error' => null,
            ]);
            $this->updateContext($run, $lockedStep, [
                'status' => AutomationStepRun::READY,
                'provisioning_job_id' => null,
                'request_snapshot_id' => null,
                'next_attempt_at' => null,
                'error' => null,
            ]);
            Audit::record('automation_workflow.step_retry_requested', $lockedStep, null, [
                'automation_run_id' => $run->id,
                'requested_by' => $user->id,
                'reason' => $reason,
                'next_attempt' => $lockedStep->attempt_count + 1,
                'max_attempts' => $this->maxAttempts($lockedStep),
            ]);

            return $lockedStep->fresh(['run', 'versionStep']);
        });
    }

    public function cancel(AutomationRun $run, User $user, string $reason): ?int
    {
        $reason = trim($reason) ?: "Cancelled by {$user->name}.";

        return DB::transaction(function () use ($run, $user, $reason): ?int {
            $lockedRun = AutomationRun::query()->lockForUpdate()->findOrFail($run->id);
            if (in_array($lockedRun->status, [AutomationRun::SUCCEEDED, AutomationRun::FAILED, AutomationRun::CANCELLED], true)) {
                $this->fail('Only an active Workflow run can be cancelled.');
            }
            $stepRuns = $lockedRun->stepRuns()->with('versionStep')->lockForUpdate()->get();
            $activeJobId = null;
            foreach ($stepRuns as $step) {
                if (in_array($step->status, [AutomationStepRun::SUCCEEDED, AutomationStepRun::SKIPPED], true)) {
                    continue;
                }
                $job = $step->provisioningJob()->lockForUpdate()->first();
                if ($job && in_array($job->status, [JobStatus::Queued, JobStatus::Running, JobStatus::PendingApproval, JobStatus::PendingRelease], true)) {
                    $job->update([
                        'status' => JobStatus::Cancelled,
                        'error' => $reason,
                        'finished_at' => now(),
                    ]);
                    $job->events()->create([
                        'level' => 'warning',
                        'phase' => 'cancelled',
                        'message' => $reason,
                        'progress' => 100,
                        'created_at' => now(),
                    ]);
                    $this->updateAttempt($step, $job, [
                        'status' => JobStatus::Cancelled->value,
                        'failure_class' => 'cancelled',
                        'retryable' => false,
                        'decision_reason' => $reason,
                        'completed_at' => now(),
                    ]);
                    $activeJobId = $job->id;
                }
                $step->update([
                    'status' => AutomationStepRun::CANCELLED,
                    'failure_class' => 'cancelled',
                    'retryable' => false,
                    'next_attempt_at' => null,
                    'completed_at' => now(),
                    'error' => $reason,
                ]);
                $this->updateContext($lockedRun, $step, [
                    'status' => AutomationStepRun::CANCELLED,
                    'failure_class' => 'cancelled',
                    'retryable' => false,
                    'next_attempt_at' => null,
                    'error' => $reason,
                ]);
            }
            $targetJobIds = collect($lockedRun->context['provisioning']['jobs'] ?? [])
                ->flatten()
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->all();
            ProvisioningJob::query()
                ->whereIn('id', $targetJobIds)
                ->whereIn('status', [
                    JobStatus::PendingApproval, JobStatus::PendingRelease, JobStatus::Queued, JobStatus::Running,
                ])
                ->lockForUpdate()
                ->get()
                ->each(function (ProvisioningJob $job) use ($reason, &$activeJobId) {
                    $job->update([
                        'status' => JobStatus::Cancelled,
                        'error' => $reason,
                        'finished_at' => now(),
                    ]);
                    $job->events()->create([
                        'level' => 'warning',
                        'phase' => 'cancelled',
                        'message' => $reason,
                        'progress' => 100,
                        'created_at' => now(),
                    ]);
                    $activeJobId = $job->id;
                });
            $lockedRun->update([
                'status' => AutomationRun::CANCELLED,
                'completed_at' => now(),
                'error' => $reason,
            ]);
            Audit::record('automation_workflow.run_cancelled', $lockedRun, null, [
                'cancelled_by' => $user->id,
                'reason' => $reason,
                'active_provisioning_job_id' => $activeJobId,
            ]);

            return $activeJobId;
        });
    }

    public function timeout(AutomationStepRun $stepRun): ?int
    {
        return DB::transaction(function () use ($stepRun): ?int {
            $lockedStep = AutomationStepRun::query()->lockForUpdate()->findOrFail($stepRun->id);
            $lockedStep->loadMissing('versionStep');
            $timeoutSeconds = $lockedStep->versionStep?->timeout_seconds;
            $job = $lockedStep->provisioningJob()->lockForUpdate()->first();
            if (! $timeoutSeconds || ! $job
                || ! in_array($job->status, [JobStatus::Queued, JobStatus::Running], true)) {
                return null;
            }
            $attempt = $lockedStep->attempts()
                ->where('provisioning_job_id', $job->id)
                ->first();
            $deadlineStartedAt = $attempt?->scheduled_at ?? $job->created_at;
            if (! $deadlineStartedAt || $deadlineStartedAt->copy()->addSeconds($timeoutSeconds)->isFuture()) {
                return null;
            }
            $message = "Workflow step exceeded its immutable {$timeoutSeconds}-second timeout.";
            $job->update([
                'status' => JobStatus::Failed,
                'error' => $message,
                'provider_error_code' => 'WorkflowStepTimeout',
                'provider_error' => [
                    'classification' => 'timeout',
                    'timeout_seconds' => $timeoutSeconds,
                    'automation_run_id' => $lockedStep->automation_run_id,
                    'automation_step_run_id' => $lockedStep->id,
                ],
                'finished_at' => now(),
            ]);
            $job->events()->create([
                'level' => 'error',
                'phase' => 'workflow_timeout',
                'message' => $message,
                'progress' => 100,
                'created_at' => now(),
            ]);
            Audit::record('automation_workflow.step_timed_out', $lockedStep, null, [
                'automation_run_id' => $lockedStep->automation_run_id,
                'provisioning_job_id' => $job->id,
                'attempt' => $lockedStep->attempt_count,
                'timeout_seconds' => $timeoutSeconds,
            ]);

            return $job->id;
        });
    }

    public function maxAttempts(AutomationStepRun $stepRun): int
    {
        $stepRun->loadMissing('versionStep');
        $policy = $stepRun->versionStep?->retry_policy ?? [];

        return (int) ($policy['max_attempts'] ?? 1);
    }

    private function updateAttempt(AutomationStepRun $stepRun, ProvisioningJob $job, array $changes): void
    {
        AutomationStepAttempt::query()
            ->where('automation_step_run_id', $stepRun->id)
            ->where('provisioning_job_id', $job->id)
            ->update($changes);
    }

    private function resolveAggregateValue(mixed $value, AutomationRun $run, AutomationStepRun $stepRun): array
    {
        if (! is_string($value) || preg_match(self::AGGREGATE_PATTERN, $value, $match) !== 1) {
            $this->fail('Runtime aggregate mappings must contain one exact fan-out reference.');
        }
        $sourceStepKey = $match[1];
        $outputField = $match[2];

        $parent = $run->stepRuns->first(
            fn (AutomationStepRun $candidate) => $candidate->parent_step_run_id === null
                && $candidate->versionStep->step_key === $sourceStepKey,
        );
        if (! $parent) {
            $this->fail("Fan-out source '{$sourceStepKey}' is unavailable at runtime.");
        }
        if (($parent->sequence ?? PHP_INT_MAX) >= $stepRun->sequence) {
            $this->fail("Fan-out source '{$sourceStepKey}' is not an earlier step.");
        }
        if ($parent->status !== AutomationStepRun::SUCCEEDED) {
            $this->fail("Fan-out source '{$sourceStepKey}' has not succeeded.");
        }

        $children = AutomationStepRun::query()
            ->where('parent_step_run_id', $parent->id)
            ->orderBy('sequence_in_fanout')
            ->get();

        $values = [];
        foreach ($children as $child) {
            if ($child->status !== AutomationStepRun::SUCCEEDED) {
                $this->fail("Fan-out source '{$sourceStepKey}' node {$child->sequence_in_fanout} did not succeed; its output cannot be aggregated.");
            }
            if (! is_array($child->outputs) || ! array_key_exists($outputField, $child->outputs)) {
                $this->fail("Fan-out output '{$sourceStepKey}.{$outputField}' is unavailable for node {$child->sequence_in_fanout}.");
            }
            $values[] = $child->outputs[$outputField];
        }

        return $values;
    }

    private function resolveValue(mixed $value, AutomationRun $run, AutomationStepRun $stepRun): mixed
    {
        if (is_string($value) && preg_match(self::WORKFLOW_INPUT_PATTERN, $value, $match) === 1) {
            if (! array_key_exists($match[1], $run->workflow_inputs)) {
                $this->fail("Workflow input '{$match[1]}' is unavailable at runtime.");
            }

            return $run->workflow_inputs[$match[1]];
        }
        if (is_string($value) && preg_match(self::STEP_OUTPUT_PATTERN, $value, $match) === 1) {
            $source = $run->context['steps'][$match[1]] ?? null;
            if (! is_array($source) || ($source['sequence'] ?? PHP_INT_MAX) >= $stepRun->sequence) {
                $this->fail("Workflow output source '{$match[1]}' is not an earlier step.");
            }
            if (($source['status'] ?? null) !== AutomationStepRun::SUCCEEDED) {
                $this->fail("Workflow output source '{$match[1]}' has not succeeded.");
            }
            if (! is_array($source['outputs'] ?? null) || ! array_key_exists($match[2], $source['outputs'])) {
                $this->fail("Workflow output '{$match[1]}.{$match[2]}' is unavailable at runtime.");
            }

            return $source['outputs'][$match[2]];
        }
        if (is_string($value) && str_contains($value, '{{')) {
            $this->fail('Runtime mappings must contain one exact validated Workflow reference.');
        }

        return $value;
    }

    private function hasResolvedInputs(AutomationStepRun $stepRun): bool
    {
        return is_array($stepRun->resolved_inputs)
            && in_array($stepRun->status, [
                AutomationStepRun::READY,
                AutomationStepRun::QUEUED,
                AutomationStepRun::RUNNING,
                AutomationStepRun::WAITING_APPROVAL,
                AutomationStepRun::WAITING_RELEASE,
                AutomationStepRun::SUCCEEDED,
            ], true);
    }

    private function updateContext(AutomationRun $run, AutomationStepRun $stepRun, array $changes): void
    {
        $stepRun->loadMissing('versionStep');
        $context = $run->context ?? [];
        $key = $stepRun->versionStep->step_key;
        $context['steps'][$key] = [
            ...($context['steps'][$key] ?? []),
            ...$changes,
        ];
        $run->update(['context' => $context]);
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item) => $this->canonicalize($item), $value);
        }

        ksort($value, SORT_STRING);

        return array_map(fn (mixed $item) => $this->canonicalize($item), $value);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['automation_workflow_run' => $message]);
    }
}
