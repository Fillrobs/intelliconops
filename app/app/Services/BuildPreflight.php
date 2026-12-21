<?php

namespace App\Services;

use App\Models\BlueprintVersion;
use App\Models\VmGroup;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BuildPreflight
{
    public function __construct(
        private readonly CloudWorker $worker,
        private readonly IacBlueprintBindingContext $bindingContext,
    ) {}

    public function run(VmGroup $group, array $parameters): array
    {
        $group->loadMissing('cloudAccount');
        if ($group->cloudAccount->provider === 'mock') {
            return [
                'ok' => true,
                'checks' => [[
                    'key' => 'simulator',
                    'label' => 'Simulator',
                    'status' => 'pass',
                    'message' => 'Simulator builds do not require Azure preflight checks.',
                    'details' => [],
                ]],
            ];
        }

        if ($group->cloudAccount->provider === 'aws') {
            $bindings = [];
            $version = $parameters['blueprint_version'] ?? null;
            $workflow = $parameters['workflow_definition'] ?? ($version instanceof BlueprintVersion ? $version->workflow_definition : []);
            if (collect(data_get($workflow, 'steps', []))
                ->contains(fn ($step) => data_get($step, 'type') === 'opentofu'
                    && data_get($step, 'config.module_key') === 'aws/linux_vm')) {
                $account = $this->bindingContext->for($group->cloudAccount, $parameters)['cloud_account'];
                $bindings = [
                    'security_group_id' => $account['workload_security_group_id'],
                    'key_name' => $account['key_name'],
                ];
            }

            return $this->worker->preflight($group->cloudAccount, [
                'location' => strtolower($group->region),
                'resource_group' => '',
                'size' => $parameters['size'],
                'image' => $parameters['image'] ?? '',
                'subnet_id' => $parameters['subnet_id'] ?? '',
                'public_ip' => (bool) ($parameters['public_ip'] ?? false),
                'ingress' => array_values($parameters['ingress'] ?? []),
                'zone' => $parameters['zone'] ?? null,
                ...$bindings,
            ]);
        }

        if ($group->cloudAccount->provider === 'gcp') {
            $result = $this->worker->preflight($group->cloudAccount, [
                'location' => strtolower($group->region),
                'resource_group' => '',
                'size' => $parameters['size'],
                'image' => $parameters['image'] ?? '',
                'subnet_id' => $parameters['subnet_id'] ?? '',
                'public_ip' => (bool) ($parameters['public_ip'] ?? false),
                'ingress' => array_values($parameters['ingress'] ?? []),
                'zone' => $parameters['zone'] ?? null,
            ]);

            if ($parameters['requires_automation'] ?? false) {
                try {
                    $keyStatus = $this->worker->automationSshKeyStatus();
                    $connectivityReady = ($group->cloudAccount->connectivity_state['provisioned'] ?? false) === true;
                    $automationReady = $keyStatus['configured'] && $connectivityReady;
                    $message = match (true) {
                        ! $keyStatus['configured'] => 'Provision the automation SSH key from the cloud account connectivity page.',
                        ! $connectivityReady => 'Private connectivity must be provisioned and verified before running this blueprint.',
                        default => 'Private connectivity and the worker-managed SSH identity are ready for Ansible.',
                    };
                } catch (RuntimeException $exception) {
                    $automationReady = false;
                    $message = 'Automation SSH readiness could not be verified: '.$exception->getMessage();
                }
                $result['checks'][] = [
                    'key' => 'automation_ssh',
                    'label' => 'Automation SSH',
                    'status' => $automationReady ? 'pass' : 'fail',
                    'message' => $message,
                    'details' => [],
                ];
                $result['ok'] = ($result['ok'] ?? false) && $automationReady;
            }

            return $result;
        }

        $result = $this->worker->preflight($group->cloudAccount, [
            'location' => strtolower($group->region),
            'resource_group' => $group->resource_group_name,
            'size' => $parameters['size'],
            'image' => $parameters['image'],
            'subnet_id' => $parameters['subnet_id'],
            'public_ip' => (bool) ($parameters['public_ip'] ?? false),
            'ingress' => array_values($parameters['ingress'] ?? []),
            'zone' => $parameters['zone'] ?? null,
        ]);

        if ($parameters['requires_automation'] ?? false) {
            try {
                $keyStatus = $this->worker->automationSshKeyStatus();
                $connectivityReady = ($group->cloudAccount->connectivity_state['provisioned'] ?? false) === true;
                $automationReady = $keyStatus['configured'] && $connectivityReady;
                $message = match (true) {
                    ! $keyStatus['configured'] => 'Provision the automation SSH key from the cloud account connectivity page.',
                    ! $connectivityReady => 'Private connectivity must be provisioned and verified before running this blueprint.',
                    default => 'Private connectivity and the worker-managed SSH identity are ready for Ansible.',
                };
            } catch (RuntimeException $exception) {
                $automationReady = false;
                $message = 'Automation SSH readiness could not be verified: '.$exception->getMessage();
            }
            $result['checks'][] = [
                'key' => 'automation_ssh',
                'label' => 'Automation SSH',
                'status' => $automationReady ? 'pass' : 'fail',
                'message' => $message,
                'details' => [],
            ];
            $result['ok'] = ($result['ok'] ?? false) && $automationReady;
        }

        return $result;
    }

    public function ensurePasses(VmGroup $group, array $parameters): array
    {
        try {
            $result = $this->run($group, $parameters);
        } catch (RuntimeException $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'preflight' => 'Preflight could not be completed. Please try again shortly.',
            ]);
        }
        if (! ($result['ok'] ?? false)) {
            $failures = collect($result['checks'] ?? [])
                ->where('status', 'fail')
                ->pluck('message')
                ->filter()
                ->values();
            throw ValidationException::withMessages([
                'preflight' => 'Preflight failed: '.$failures->join(' '),
            ]);
        }

        return $result;
    }
}
