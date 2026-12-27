<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\AutomationRun;
use App\Models\AutomationWorkflowVersion;
use App\Models\BlueprintVersion;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\RequestSnapshot;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AutomationTargetSetProvisioner
{
    public const ERROR_KEY = 'automation_workflow_run';

    /** @var array<int, string> */
    private const SPEC_FIELDS = [
        'count', 'module_key', 'module_version', 'cloud_account_id', 'vm_group_id',
        'blueprint_version_id', 'inputs',
    ];

    public function __construct(
        private readonly IacModuleCatalog $catalog,
        private readonly IacDeploymentManager $manager,
        private readonly BlueprintCatalogueAccess $catalogue,
        private readonly BlueprintWorkflowValidator $workflows,
        private readonly BlueprintOutputService $contracts,
        private readonly IdempotencyService $idempotency,
    ) {}

    /**
     * Split a run's target set into existing-VM roles and provisioning specs.
     *
     * @param  array<string, mixed>  $targetSet
     * @return array{role_vm_target_set: array<string, array<int, int>>, provisioning_specs: array<string, array<string, mixed>>}
     */
    public function split(
        AutomationWorkflowVersion $version,
        array $targetSet,
        VirtualMachine $selectedVm,
        User $user,
    ): array {
        $declaredRoles = $version->steps
            ->pluck('target_role')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $fanOutRoles = $version->steps
            ->where('fan_out', true)
            ->pluck('target_role')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $joinRoles = $version->steps
            ->filter(fn ($step) => ! $step->fan_out && is_array($step->join_on) && $step->join_on !== [])
            ->pluck('target_role')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $unknownRoles = array_values(array_diff(array_keys($targetSet), $declaredRoles));
        if ($unknownRoles !== []) {
            $this->fail('The target set declares roles not referenced by any step: '.implode(', ', $unknownRoles).'.');
        }
        $missingRoles = array_values(array_diff($declaredRoles, array_keys($targetSet)));
        if ($missingRoles !== []) {
            $this->fail('The target set is missing a VM for role'.(count($missingRoles) === 1 ? '' : 's').': '.implode(', ', $missingRoles).'.');
        }

        $vmTargetSet = [];
        $provisioningSpecs = [];
        foreach ($targetSet as $role => $value) {
            if (! is_string($role) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $role) !== 1) {
                $this->fail("Target set role '{$role}' is not a valid role name.");
            }
            if (! is_array($value) || $value === []) {
                $this->fail("Target set role '{$role}' must be a non-empty list of VM IDs or a provisioning spec.");
            }

            if (array_key_exists('provision', $value)) {
                if (count($value) !== 1) {
                    $this->fail("Target set role '{$role}' must contain only a 'provision' key when provisioning new VMs.");
                }
                $provisioningSpecs[$role] = $this->validateSpec(
                    $role,
                    $value['provision'],
                    $selectedVm,
                    $user,
                    in_array($role, $fanOutRoles, true),
                    in_array($role, $joinRoles, true),
                    $version->steps->contains(
                        fn ($step) => $step->blueprintVersion?->approved_review_id !== null
                    ),
                );

                continue;
            }

            if (! array_is_list($value)) {
                $this->fail("Target set role '{$role}' must be a non-empty list of VM IDs or a provisioning spec.");
            }
            $vmTargetSet[$role] = $value;
        }

        return [
            'role_vm_target_set' => $vmTargetSet,
            'provisioning_specs' => $provisioningSpecs,
        ];
    }

    /**
     * @return array{count: int, module_key: string, module_version: string, cloud_account_id: int, vm_group_id?: int, blueprint_version_id?: int, inputs: array<string, mixed>}
     */
    private function validateSpec(
        string $role,
        mixed $spec,
        VirtualMachine $selectedVm,
        User $user,
        bool $fanOut,
        bool $join,
        bool $governed,
    ): array {
        if (! is_array($spec) || array_is_list($spec)) {
            $this->fail("Target set role '{$role}' provisioning spec must be an object.");
        }
        $unknown = array_values(array_diff(array_keys($spec), self::SPEC_FIELDS));
        if ($unknown !== []) {
            $this->fail("Target set role '{$role}' provisioning spec contains unsupported fields: ".implode(', ', $unknown).'.');
        }

        $count = $spec['count'] ?? null;
        if (is_string($count) && ctype_digit($count)) {
            $count = (int) $count;
        }
        if (! is_int($count) || $count < 1 || $count > 50) {
            $this->fail("Target set role '{$role}' provisioning spec count must be an integer between 1 and 50.");
        }
        if ($count !== 1 && ! $fanOut && ! $join) {
            $this->fail("Target set role '{$role}' must provision exactly one VM because no step fans out over it or joins it.");
        }

        $moduleKey = $spec['module_key'] ?? null;
        $moduleVersion = $spec['module_version'] ?? null;
        if (! is_string($moduleKey) || ! is_string($moduleVersion)) {
            $this->fail("Target set role '{$role}' provisioning spec requires a module_key and module_version.");
        }
        $module = $this->catalog->find($moduleKey, $moduleVersion);
        if ($module === null) {
            $this->fail("Target set role '{$role}' provisioning spec references an unindexed module '{$moduleKey}'.");
        }

        $accountId = $spec['cloud_account_id'] ?? null;
        if (is_string($accountId) && ctype_digit($accountId)) {
            $accountId = (int) $accountId;
        }
        if (! is_int($accountId)) {
            $this->fail("Target set role '{$role}' provisioning spec requires an integer cloud_account_id.");
        }
        $account = CloudAccount::query()->find($accountId);
        if (! $account || ! $account->enabled) {
            $this->fail("Target set role '{$role}' provisioning spec references a missing or disabled cloud account.");
        }
        if ($account->provider !== $module['provider']) {
            $this->fail("Target set role '{$role}' provisioning spec module '{$moduleKey}' does not match the account provider '{$account->provider}'.");
        }

        $blueprintVersionId = $this->integerField($spec['blueprint_version_id'] ?? null);
        $inputs = $spec['inputs'] ?? [];
        if (! is_array($inputs) || array_is_list($inputs)) {
            $this->fail("Target set role '{$role}' provisioning spec inputs must be an object.");
        }
        $moduleInputs = collect($module['inputs'])->keyBy('name');
        $blueprintSchemaInputs = collect();
        if ($blueprintVersionId !== null) {
            $schema = BlueprintVersion::find($blueprintVersionId)?->schema ?? [];
            $blueprintSchemaInputs = collect($schema['properties'] ?? []);
        }
        foreach ($moduleInputs as $name => $definition) {
            if (($definition['required'] ?? false)
                && $blueprintVersionId === null
                && ! isset($definition['binding'])
                && $name !== 'name'
                && ! array_key_exists($name, $inputs)) {
                $this->fail("Target set role '{$role}' provisioning spec is missing the required module input '{$name}'.");
            }
        }
        foreach (array_keys($inputs) as $name) {
            if (! $moduleInputs->has($name) && ! $blueprintSchemaInputs->has($name)) {
                $this->fail("Target set role '{$role}' provisioning spec input '{$name}' is not declared by module '{$moduleKey}'.");
            }
        }

        $validated = [
            'count' => $count,
            'module_key' => $moduleKey,
            'module_version' => $moduleVersion,
            'cloud_account_id' => $accountId,
            'inputs' => $inputs,
        ];

        if ($governed) {
            $groupId = $this->integerField($spec['vm_group_id'] ?? null);
            if ($blueprintVersionId === null || $groupId === null) {
                $this->fail("Target set role '{$role}' requires blueprint_version_id and vm_group_id for governed automatic provisioning.");
            }

            $blueprintVersion = BlueprintVersion::query()->with(['blueprint', 'approvedReview'])->find($blueprintVersionId);
            if (! $blueprintVersion?->isExecutionEligible() || $blueprintVersion->approved_review_id === null) {
                $this->fail("Target set role '{$role}' must reference an independently approved provisioning Blueprint version.");
            }
            if ($blueprintVersion->blueprint->provider !== $account->provider) {
                $this->fail("Target set role '{$role}' provisioning Blueprint provider does not match the cloud account.");
            }
            $step = collect($blueprintVersion->workflow_definition['steps'] ?? [])->first(
                fn (array $step) => ($step['type'] ?? null) === 'opentofu'
                    && data_get($step, 'config.module_key') === $moduleKey
                    && data_get($step, 'config.module_version') === $moduleVersion
            );
            if (! $step || ! IacModuleSourceService::validChecksum(data_get($step, 'config.module_source_checksum'))) {
                $this->fail("Target set role '{$role}' provisioning Blueprint does not pin the selected module source.");
            }

            $group = VmGroup::query()->with(['members', 'cloudAccount'])->find($groupId);
            if (! $group || (int) $group->cloud_account_id !== (int) $accountId
                || ! $this->catalogue->canConsumeVersion($blueprintVersion, $group, $user)) {
                $this->fail("Target set role '{$role}' VM group is unavailable or outside the provisioning Blueprint scope.");
            }

            $validated['blueprint_version_id'] = $blueprintVersionId;
            $validated['vm_group_id'] = $groupId;
        } elseif (isset($spec['blueprint_version_id']) || isset($spec['vm_group_id'])) {
            $this->fail("Target set role '{$role}' governance fields require an independently governed Workflow.");
        }

        return $validated;
    }

    public function needsProvisioning(AutomationRun $run): bool
    {
        return filled($run->provisioning_specs);
    }

    public function markProvisioningDispatched(AutomationRun $run): void
    {
        $context = $run->context ?? [];
        $context['provisioning'] = [
            ...($context['provisioning'] ?? []),
            'job_dispatched_at' => now()->toIso8601String(),
        ];
        $run->update(['context' => $context]);
    }

    /**
     * Provision every pending role's VMs, bind them into the run's target set,
     * and clear the run's provisioning specs. Re-advancement is the caller's job.
     */
    public function provision(AutomationRun $run): AutomationRun
    {
        $run->loadMissing(['starter', 'version.steps', 'stepRuns.versionStep']);
        $user = $run->starter;
        if (! $user) {
            $this->fail('The Workflow run starter is unavailable.');
        }

        $specs = $run->provisioning_specs ?? [];
        $targetSet = $run->target_set ?? [];
        $provisionedByRole = [];

        try {
            foreach ($specs as $role => $spec) {
                if (isset($spec['blueprint_version_id'])) {
                    DB::transaction(function () use ($run, $user, $role, $spec) {
                        $jobs = [];
                        for ($i = 0; $i < $spec['count']; $i++) {
                            $jobs[] = $this->queueGovernedNode($run, $user, $role, $spec, $i);
                        }
                        $this->recordGovernedJobs($run, $role, $jobs);
                    });

                    continue;
                }
                $vms = [];
                for ($i = 0; $i < $spec['count']; $i++) {
                    $vms[] = $this->provisionNode($run, $user, $role, $spec, $i);
                }
                $provisionedByRole[$role] = $vms;
                $targetSet[$role] = array_map(fn (VirtualMachine $vm) => $vm->id, $vms);
            }
        } catch (Throwable $exception) {
            $message = $exception instanceof ValidationException
                ? implode(' ', $exception->errors()[self::ERROR_KEY] ?? [$exception->getMessage()])
                : ($exception->getMessage() ?: 'Target provisioning failed.');
            $this->failRun($run, $message);

            throw $exception;
        }

        if ($provisionedByRole !== [] && $this->governedJobs($run->fresh())->isEmpty()) {
            return $this->finishProvisioning($run, $targetSet, $provisionedByRole);
        }

        return $run->fresh(['starter', 'virtualMachine', 'stepRuns.versionStep', 'stepRuns.nodeVm']);
    }

    public function synchronize(AutomationRun $run): AutomationRun
    {
        $jobs = $this->governedJobs($run);
        $expected = collect($run->context['provisioning']['jobs'] ?? [])->flatten()->count();
        if ($expected === 0) {
            return $run->fresh();
        }
        if ($jobs->count() !== $expected) {
            $this->failRun($run, 'A governed target provisioning job is unavailable; no further workflow execution will occur.');

            return $run->fresh();
        }
        $failed = $jobs->first(
            fn (ProvisioningJob $job) => in_array($job->status, [
                JobStatus::Failed, JobStatus::Rejected, JobStatus::Cancelled,
            ], true)
        );
        if ($failed) {
            foreach ($jobs as $job) {
                if ($job->id === $failed->id
                    || ! in_array($job->status, [
                        JobStatus::PendingApproval, JobStatus::PendingRelease, JobStatus::Queued,
                    ], true)) {
                    continue;
                }
                $job->update([
                    'status' => JobStatus::Cancelled,
                    'error' => 'A sibling governed target request failed or was declined.',
                    'finished_at' => now(),
                ]);
                $job->events()->create([
                    'level' => 'warning',
                    'phase' => 'target_provisioning',
                    'message' => 'A sibling governed target request failed or was declined.',
                    'progress' => 100,
                    'created_at' => now(),
                ]);
            }
            $message = $failed->error ?: "Target provisioning job {$failed->id} did not complete.";
            $this->failRun($run, $message);

            return $run->fresh();
        }
        if ($jobs->contains(fn (ProvisioningJob $job) => $job->status !== JobStatus::Succeeded)) {
            return $run->fresh();
        }

        $targetSet = $run->target_set ?? [];
        $provisionedByRole = [];
        foreach (($run->context['provisioning']['jobs'] ?? []) as $role => $jobIds) {
            $provisionedByRole[$role] = [];
            foreach ($jobIds as $jobId) {
                $job = $jobs->get((int) $jobId);
                if (! $job?->virtualMachine) {
                    $this->failRun($run, "Target provisioning job {$jobId} did not produce an inventoried VM.");

                    return $run->fresh();
                }
                $provisionedByRole[$role][] = $job->virtualMachine;
                $targetSet[$role][] = $job->virtual_machine_id;
            }
            $targetSet[$role] = array_values(array_unique($targetSet[$role]));
        }

        return $this->finishProvisioning($run, $targetSet, $provisionedByRole);
    }

    private function finishProvisioning(AutomationRun $run, array $targetSet, array $provisionedByRole): AutomationRun
    {
        DB::transaction(function () use ($run, $targetSet, $provisionedByRole) {
            $locked = AutomationRun::query()->lockForUpdate()->findOrFail($run->id);
            $context = $locked->context ?? [];
            foreach ($provisionedByRole as $role => $vms) {
                $first = $vms[0]->id;
                $locked->stepRuns()
                    ->whereNull('parent_step_run_id')
                    ->whereNull('node_vm_id')
                    ->whereHas('versionStep', fn ($query) => $query
                        ->where('target_role', $role)
                        ->where('fan_out', false))
                    ->update(['node_vm_id' => $first]);

                foreach ($locked->stepRuns as $stepRun) {
                    if ($stepRun->versionStep?->target_role !== $role) {
                        continue;
                    }
                    $context['steps'][$stepRun->versionStep->step_key]['target'] = [
                        'role' => $role,
                        'provisioned' => true,
                        'virtual_machines' => array_map(
                            fn (VirtualMachine $vm) => [
                                'virtual_machine_id' => $vm->id,
                                'external_id' => $vm->external_id,
                                'provider' => $vm->provider,
                            ],
                            $vms,
                        ),
                    ];
                }
            }
            $context['target']['target_set'] = $targetSet;
            $context['provisioning'] = [
                ...($context['provisioning'] ?? []),
                'completed_at' => now()->toIso8601String(),
                'roles' => array_keys($provisionedByRole),
            ];

            $locked->update([
                'target_set' => $targetSet,
                'provisioning_specs' => null,
                'context' => $context,
            ]);
            Audit::record('automation_workflow.targets_provisioned', $locked, null, [
                'automation_run_id' => $locked->id,
                'roles' => array_keys($provisionedByRole),
                'target_set' => $targetSet,
            ]);
        });

        return $run->fresh(['starter', 'virtualMachine', 'stepRuns.versionStep', 'stepRuns.nodeVm']);
    }

    private function queueGovernedNode(
        AutomationRun $run,
        User $user,
        string $role,
        array $spec,
        int $index,
    ): ProvisioningJob {
        $version = BlueprintVersion::query()->with('blueprint')->findOrFail($spec['blueprint_version_id']);
        $group = VmGroup::query()->with(['members', 'cloudAccount'])->findOrFail($spec['vm_group_id']);
        abort_unless($version->isExecutionEligible() && $version->approved_review_id !== null, 409, 'The provisioning Blueprint approval is no longer valid.');
        abort_unless($this->catalogue->canConsumeVersion($version, $group, $user), 403, 'The provisioning Blueprint is unavailable to this VM group and user.');

        $workflow = $this->workflows->validate($version->workflow_definition ?? []);
        $moduleStep = collect($workflow['steps'])->first(
            fn (array $step) => ($step['type'] ?? null) === 'opentofu'
                && data_get($step, 'config.module_key') === $spec['module_key']
                && data_get($step, 'config.module_version') === $spec['module_version']
        );
        abort_unless($moduleStep, 409, 'The approved provisioning workflow no longer matches the target role specification.');
        $inputs = $this->blueprintInputs(
            $moduleStep['config']['inputs'] ?? [],
            $spec['inputs'] ?? [],
            $this->nodeName($run, $role, $index),
            array_keys($version->schema['properties'] ?? []),
        );
        $inputs = $this->contracts->validateInputs(
            [...($version->defaults ?? []), ...$inputs],
            $version->schema ?? ['type' => 'object', 'properties' => [], 'required' => []],
        );
        $workflowChecksum = $this->workflows->checksum($workflow);
        abort_unless(hash_equals((string) $version->workflow_checksum, $workflowChecksum), 409, 'The approved provisioning workflow checksum is invalid.');

        $name = $inputs['name'];
        $region = (string) ($inputs['region'] ?? $group->region);
        $resourceGroup = (string) ($inputs['resource_group_name'] ?? $group->resource_group_name);
        $size = (string) ($inputs['size'] ?? $inputs['instance_type'] ?? $inputs['machine_type'] ?? 'unknown');
        $image = (string) ($inputs['image'] ?? $version->defaults['image'] ?? 'ubuntu-24.04');
        $disk = (int) ($inputs['os_disk_gb'] ?? $inputs['root_volume_gb'] ?? 32);
        $network = [
            'subnet_id' => $inputs['network']['subnet_id'] ?? $inputs['subnet_id'] ?? $inputs['subnetwork'] ?? null,
            'public_ip' => (bool) ($inputs['network']['public_ip'] ?? $inputs['public_ip'] ?? $inputs['associate_public_ip'] ?? false),
        ];
        $metadata = ['run_ansible' => false, 'automation_run_id' => $run->id, 'target_role' => $role];
        $vm = VirtualMachine::query()->firstOrCreate(
            ['cloud_account_id' => $group->cloud_account_id, 'name' => $name],
            [
                'vm_group_id' => $group->id,
                'blueprint_id' => $version->blueprint_id,
                'owner_user_id' => $user->id,
                'provider' => $group->cloudAccount->provider,
                'status' => 'requested',
                'region' => $region,
                'resource_group_name' => $resourceGroup,
                'size' => $size,
                'image' => $image,
                'os_disk_gb' => $disk,
                'network' => $network,
                'metadata' => $metadata,
                'desired_state' => [
                    'name' => $name, 'region' => $region, 'size' => $size,
                    'image' => $image, 'os_disk_gb' => $disk,
                ],
            ],
        );
        abort_unless((int) $vm->vm_group_id === (int) $group->id
            && (int) $vm->blueprint_id === (int) $version->blueprint_id, 409, 'The generated target VM name is already owned by another governed request.');

        $request = [
            'name' => $name,
            'region' => $region,
            'resource_group_name' => $resourceGroup,
            'size' => $size,
            'image' => $image,
            'os_disk_gb' => $disk,
            'network' => $network,
            'metadata' => $metadata,
            'blueprint_version_id' => $version->id,
            'bundle_checksum' => $version->bundle_checksum,
            'vm_group_id' => $group->id,
            'cloud_account_id' => $group->cloud_account_id,
            'automation_run_id' => $run->id,
            'automation_target_role' => $role,
            'automation_target_index' => $index,
            'blueprint_inputs' => $inputs,
        ];
        $requiresApproval = (bool) data_get($version->source_bundle, 'spec.requires_approval');

        [$job, $created] = $this->idempotency->firstOrCreate([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $user->id,
            'action' => 'create',
            'status' => $requiresApproval ? JobStatus::PendingApproval : JobStatus::PendingRelease,
            'request' => $request,
        ], $request);
        if (! $created) {
            return $job;
        }

        RequestSnapshot::create([
            'provisioning_job_id' => $job->id,
            'virtual_machine_id' => $vm->id,
            'blueprint_id' => $version->blueprint_id,
            'blueprint_version' => $version->version,
            'blueprint_version_id' => $version->id,
            'bundle_checksum' => $version->bundle_checksum,
            'request_params' => $request,
            'output_schema' => $version->output_schema,
            'workflow_definition' => $workflow,
            'workflow_checksum' => $workflowChecksum,
            'effective_policy' => [
                'execution_mode' => 'workflow_target_provisioning',
                'automation_run_id' => $run->id,
                'target_role' => $role,
                'requires_approval' => $requiresApproval,
                'group_role' => $group->roleFor($user),
                'provider' => $group->cloudAccount->provider,
            ],
            'approval_required' => $requiresApproval ? 'yes' : 'no',
            'requested_by' => $user->id,
        ]);
        $job->events()->create([
            'phase' => $requiresApproval ? 'approval' : 'execution_release',
            'message' => $requiresApproval
                ? "Workflow target provisioning for role '{$role}' is awaiting operational approval."
                : "Workflow target provisioning for role '{$role}' is awaiting operator release.",
            'progress' => 5,
            'created_at' => now(),
        ]);
        Audit::record('automation_workflow.target_provisioning_requested', $job, null, [
            'automation_run_id' => $run->id,
            'target_role' => $role,
            'target_index' => $index,
            'blueprint_version_id' => $version->id,
        ]);

        return $job;
    }

    private function recordGovernedJobs(AutomationRun $run, string $role, array $jobs): void
    {
        DB::transaction(function () use ($run, $role, $jobs) {
            $locked = AutomationRun::query()->lockForUpdate()->findOrFail($run->id);
            $context = $locked->context ?? [];
            $context['provisioning']['jobs'][$role] = array_map(
                fn (ProvisioningJob $job) => $job->id,
                $jobs,
            );
            $locked->update(['context' => $context]);
        });
    }

    private function governedJobs(AutomationRun $run)
    {
        $ids = collect($run->context['provisioning']['jobs'] ?? [])->flatten()->map(
            fn ($id) => (int) $id
        )->all();

        return ProvisioningJob::query()
            ->with('virtualMachine')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    private function integerField(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }

    private function blueprintInputs(array $moduleBindings, array $provisioningInputs, string $name, array $allowed): array
    {
        $inputs = $provisioningInputs;
        foreach ($moduleBindings as $moduleInput => $binding) {
            $value = array_key_exists($moduleInput, $provisioningInputs)
                ? $provisioningInputs[$moduleInput]
                : null;
            if ($value === null && $moduleInput !== 'name') {
                continue;
            }
            if ($moduleInput === 'name') {
                $value = $name;
            }
            if (is_string($binding)
                && preg_match('/^\{\{\s*inputs\.([a-z][a-z0-9_.]*)\s*\}\}$/i', $binding, $matches) === 1) {
                data_set($inputs, $matches[1], $value);
            }
        }
        $inputs = array_intersect_key($inputs, array_flip($allowed));
        $inputs['name'] = $name;

        return $inputs;
    }

    private function provisionNode(
        AutomationRun $run,
        User $user,
        string $role,
        array $spec,
        int $index,
    ): VirtualMachine {
        $inputs = $spec['inputs'];
        $inputs['name'] = $this->nodeName($run, $role, $index);

        $deployment = $this->manager->create($user, [
            'cloud_account_id' => $spec['cloud_account_id'],
            'automation_run_id' => $run->id,
            'name' => Str::limit("{$role}-{$index}", 128, ''),
            'description' => "Provisioned for automation run {$run->id}, role '{$role}'.",
            'module_key' => $spec['module_key'],
            'module_version' => $spec['module_version'],
            'inputs' => $inputs,
        ]);

        $validation = $this->manager->validate($deployment->fresh(), $user);
        if (! $validation['ok']) {
            $this->fail('Target provisioning validation failed: '.($validation['run']->error_summary ?? 'unknown error'));
        }
        $plan = $this->manager->plan($deployment->fresh(), $user);
        if (! $plan['ok']) {
            $this->fail('Target provisioning plan failed: '.($plan['run']->error_summary ?? 'unknown error'));
        }
        $approved = $this->manager->approve($deployment->fresh(), $plan['run'], $user, dispatch: false);
        if (! $approved['ok'] || ! isset($approved['run'])) {
            $this->fail('Target provisioning could not be approved: '.($approved['message'] ?? 'unknown error'));
        }
        $applied = $this->manager->applyQueued($approved['run']->fresh());
        if (! $applied['ok']) {
            $this->fail('Target provisioning apply failed: '.($applied['run']->error_summary ?? 'unknown error'));
        }

        $vm = VirtualMachine::query()->where('iac_deployment_id', $deployment->id)->first();
        if (! $vm) {
            $this->fail("Target provisioning for role '{$role}' did not produce an inventoried VM.");
        }

        return $vm;
    }

    private function nodeName(AutomationRun $run, string $role, int $index): string
    {
        return Str::lower(Str::slug(Str::limit("run-{$run->id}-{$role}-{$index}", 48, '')));
    }

    private function failRun(AutomationRun $run, string $message): void
    {
        $run->update([
            'status' => AutomationRun::FAILED,
            'completed_at' => now(),
            'error' => Str::limit($message, 2000, ''),
        ]);
        Audit::record('automation_workflow.run_failed', $run, null, [
            'automation_run_id' => $run->id,
            'reason' => 'target_provisioning',
            'error' => $message,
        ]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages([self::ERROR_KEY => $message]);
    }
}
