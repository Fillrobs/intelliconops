<?php

namespace App\Services;

use App\Models\AutomationRun;
use App\Models\AutomationWorkflowVersion;
use App\Models\CloudAccount;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AutomationTargetSetProvisioner
{
    public const ERROR_KEY = 'automation_workflow_run';

    /** @var array<int, string> */
    private const SPEC_FIELDS = ['count', 'module_key', 'module_version', 'cloud_account_id', 'inputs'];

    public function __construct(
        private readonly IacModuleCatalog $catalog,
        private readonly IacDeploymentManager $manager,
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
                    in_array($role, $fanOutRoles, true),
                    in_array($role, $joinRoles, true),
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
     * @return array{count: int, module_key: string, module_version: string, cloud_account_id: int, inputs: array<string, mixed>}
     */
    private function validateSpec(
        string $role,
        mixed $spec,
        VirtualMachine $selectedVm,
        bool $fanOut,
        bool $join,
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

        $inputs = $spec['inputs'] ?? [];
        if (! is_array($inputs) || array_is_list($inputs)) {
            $this->fail("Target set role '{$role}' provisioning spec inputs must be an object.");
        }
        $moduleInputs = collect($module['inputs'])->keyBy('name');
        foreach ($moduleInputs as $name => $definition) {
            if (($definition['required'] ?? false)
                && ! isset($definition['binding'])
                && $name !== 'name'
                && ! array_key_exists($name, $inputs)) {
                $this->fail("Target set role '{$role}' provisioning spec is missing the required module input '{$name}'.");
            }
        }
        foreach (array_keys($inputs) as $name) {
            if (! $moduleInputs->has($name)) {
                $this->fail("Target set role '{$role}' provisioning spec input '{$name}' is not declared by module '{$moduleKey}'.");
            }
        }

        return [
            'count' => $count,
            'module_key' => $moduleKey,
            'module_version' => $moduleVersion,
            'cloud_account_id' => $accountId,
            'inputs' => $inputs,
        ];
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
