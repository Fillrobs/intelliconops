<?php

namespace App\Http\Controllers;

use App\Models\CloudAccount;
use App\Models\IacDeployment;
use App\Models\IacRun;
use App\Services\CloudWorker;
use App\Services\IacDeploymentManager;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class OpenTofuController extends Controller
{
    public function index(Request $request, CloudWorker $worker)
    {
        $canPlan = $request->user()->hasPermission('iac.plan');
        $deployments = IacDeployment::with(['cloudAccount:id,name,provider', 'latestRun'])
            ->withCount('runs')
            ->latest()
            ->paginate(20);
        $accounts = $canPlan
            ? CloudAccount::query()
                ->with(['groups:id,cloud_account_id,region,resource_group_name'])
                ->where('enabled', true)
                ->whereIn('provider', ['azure', 'aws', 'gcp'])
                ->orderBy('provider')
                ->orderBy('name')
                ->get(['id', 'name', 'provider', 'settings'])
            : collect();

        try {
            $diagnostics = $worker->iacDiagnostics();
        } catch (Throwable) {
            $diagnostics = ['available' => false, 'version' => null];
        }

        return view('opentofu.index', [
            'deployments' => $deployments,
            'accounts' => $accounts,
            'canPlan' => $canPlan,
            'diagnostics' => $diagnostics,
            'stats' => [
                'total' => IacDeployment::count(),
                'ready' => IacDeployment::whereIn('status', ['ready', 'awaiting_approval', 'active'])->count(),
                'failed' => IacDeployment::where('status', 'failed')->count(),
            ],
        ]);
    }

    public function store(Request $request, IacDeploymentManager $manager, CloudWorker $worker)
    {
        $data = $request->validate($this->deploymentRules($request));
        $account = CloudAccount::findOrFail($data['cloud_account_id']);
        $moduleProvider = str($data['module_key'])->before('/')->toString();
        if (in_array($moduleProvider, ['aws', 'azure', 'gcp'], true) && $account->provider !== $moduleProvider) {
            throw ValidationException::withMessages(['cloud_account_id' => 'The selected Linux VM module requires a matching cloud account.']);
        }
        if (in_array($data['module_key'], ['aws/linux_vm', 'azure/linux_vm', 'gcp/linux_vm'], true) && ! $account->groups()->exists()) {
            throw ValidationException::withMessages(['cloud_account_id' => 'The cloud account needs a VM group before OpenTofu resources can be linked to inventory.']);
        }
        if ($data['module_key'] === 'azure/linux_vm') {
            if (! preg_match('/^[a-z][a-z0-9-]{2,62}$/', $data['inputs']['name'])) {
                throw ValidationException::withMessages(['inputs.name' => 'The Azure VM name must use lowercase letters, numbers, and hyphens.']);
            }
            if ((int) $data['inputs']['root_volume_gb'] < 30) {
                throw ValidationException::withMessages(['inputs.root_volume_gb' => 'The Azure OS disk must be at least 30 GiB.']);
            }
            if (! str_starts_with(strtolower($data['inputs']['subnet_id']), '/subscriptions/'.strtolower((string) $account->subscription_id).'/')) {
                throw ValidationException::withMessages(['inputs.subnet_id' => 'The Azure subnet must belong to the selected subscription.']);
            }
        }
        if ($data['module_key'] === 'gcp/linux_vm') {
            $projectId = strtolower((string) ($account->settings['gcp_project_id'] ?? ''));
            $serviceAccount = strtolower((string) ($account->settings['gcp_service_account_email'] ?? ''));
            $diskEncryptionKey = (string) ($account->settings['gcp_disk_encryption_key'] ?? '');
            if ($data['inputs']['project_id'] !== $projectId) {
                throw ValidationException::withMessages(['inputs.project_id' => 'The GCP project must match the selected cloud account.']);
            }
            if ($data['inputs']['service_account_email'] !== $serviceAccount) {
                throw ValidationException::withMessages(['inputs.service_account_email' => 'Use the service account configured for the selected GCP connection.']);
            }
            if ($data['inputs']['disk_encryption_key'] !== $diskEncryptionKey) {
                throw ValidationException::withMessages(['inputs.disk_encryption_key' => 'Use the customer-managed disk encryption key configured for the selected GCP connection.']);
            }
            if (! str_starts_with($data['inputs']['zone'], $data['inputs']['region'].'-')) {
                throw ValidationException::withMessages(['inputs.zone' => 'The GCP zone must belong to the selected region.']);
            }
            $expectedSubnetPrefix = 'projects/'.$projectId.'/regions/'.$data['inputs']['region'].'/subnetworks/';
            $normalizedSubnet = preg_replace('~^https://www\.googleapis\.com/compute/(?:v1|beta)/~', '', $data['inputs']['subnetwork']);
            if (! is_string($normalizedSubnet) || ! str_starts_with($normalizedSubnet, $expectedSubnetPrefix)) {
                throw ValidationException::withMessages(['inputs.subnetwork' => 'The GCP subnetwork must belong to the selected project and region.']);
            }

            try {
                $preflight = $worker->preflight($account, [
                    'location' => $data['inputs']['region'],
                    'zone' => $data['inputs']['zone'],
                    'resource_group' => $data['inputs']['project_id'],
                    'size' => $data['inputs']['machine_type'],
                    'image' => 'ubuntu-2404-lts-amd64',
                    'subnet_id' => $data['inputs']['subnetwork'],
                    'public_ip' => (bool) ($data['inputs']['associate_public_ip'] ?? false),
                    'ingress' => [],
                ]);
            } catch (Throwable $exception) {
                report($exception);
                throw ValidationException::withMessages(['inputs.machine_type' => 'GCP preflight could not verify this configuration. Check the connection and retry.']);
            }
            if (! ($preflight['ok'] ?? false)) {
                $failures = collect($preflight['checks'] ?? [])->where('status', 'fail')
                    ->pluck('message')->filter()->take(5)->implode(' ');
                throw ValidationException::withMessages(['inputs.machine_type' => $failures ?: 'GCP rejected this configuration during preflight.']);
            }
        }
        $deployment = $manager->create($request->user(), $data);

        return redirect()->route('opentofu.show', $deployment)
            ->with('success', 'OpenTofu deployment created. Run validation when you are ready.');
    }

    public function subnets(Request $request, CloudAccount $account, CloudWorker $worker)
    {
        abort_unless($account->enabled && in_array($account->provider, ['azure', 'aws', 'gcp'], true), 404);
        $data = $request->validate([
            'region' => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
        ]);

        try {
            $subnets = $worker->listSubnets($account, $data['region'] ?? null);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => strtoupper($account->provider).' subnets could not be loaded. Check the cloud connection and try again.',
                'data' => [],
            ], 502);
        }

        if ($account->provider === 'gcp') {
            $projectId = strtolower((string) ($account->settings['gcp_project_id'] ?? ''));
            $region = strtolower((string) ($data['region'] ?? $account->settings['gcp_default_region'] ?? ''));
            $prefix = 'projects/'.$projectId.'/regions/'.$region.'/subnetworks/';
            $options = collect($subnets)
                ->filter(function ($subnet) use ($prefix) {
                    if (! is_array($subnet) || ! isset($subnet['id'], $subnet['name'])) {
                        return false;
                    }
                    $normalized = preg_replace('~^https://www\.googleapis\.com/compute/(?:v1|beta)/~', '', strtolower((string) $subnet['id']));

                    return is_string($normalized) && str_starts_with($normalized, $prefix);
                })
                ->take(500)
                ->map(function ($subnet) {
                    $name = str((string) $subnet['name'])->limit(63, '')->toString();
                    $network = str((string) ($subnet['vnet_name'] ?? 'VPC network'))->limit(63, '')->toString();
                    $prefix = str((string) ($subnet['address_prefix'] ?? ''))->limit(64, '')->toString();

                    return [
                        'id' => str((string) $subnet['id'])->limit(1000, '')->toString(),
                        'name' => $name,
                        'vnet_name' => $network,
                        'resource_group' => str((string) ($subnet['resource_group'] ?? ''))->limit(100, '')->toString(),
                        'address_prefix' => $prefix,
                        'label' => $name.' — '.collect([$network, $prefix])->filter()->implode(' · '),
                    ];
                })->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

            return response()->json(['data' => $options]);
        }

        if ($account->provider === 'aws') {
            $options = collect($subnets)
                ->filter(fn ($subnet) => is_array($subnet)
                    && isset($subnet['id'])
                    && preg_match('/^subnet-[a-f0-9]{8,17}$/', (string) $subnet['id']))
                ->take(500)
                ->map(function ($subnet) {
                    $id = (string) $subnet['id'];
                    $name = str((string) ($subnet['name'] ?? $id))->limit(128, '')->toString();
                    $vpc = str((string) ($subnet['vnet_name'] ?? 'VPC'))->limit(128, '')->toString();
                    $az = str((string) ($subnet['resource_group'] ?? ''))->limit(64, '')->toString();
                    $prefix = str((string) ($subnet['address_prefix'] ?? ''))->limit(64, '')->toString();
                    $context = collect([$vpc, $az, $prefix])->filter()->implode(' · ');

                    return [
                        'id' => $id,
                        'name' => $name,
                        'vnet_name' => $vpc,
                        'resource_group' => $az,
                        'address_prefix' => $prefix,
                        'label' => $name.($context ? ' — '.$context : ''),
                    ];
                })
                ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all();

            return response()->json(['data' => $options]);
        }

        $subscriptionPrefix = '/subscriptions/'.strtolower((string) $account->subscription_id).'/';
        $options = collect($subnets)
            ->filter(fn ($subnet) => is_array($subnet)
                && isset($subnet['id'], $subnet['name'])
                && str_starts_with(strtolower((string) $subnet['id']), $subscriptionPrefix)
                && strtolower((string) $subnet['name']) !== 'gatewaysubnet')
            ->take(500)
            ->map(function ($subnet) {
                $name = str((string) $subnet['name'])->limit(128, '')->toString();
                $vnet = str((string) ($subnet['vnet_name'] ?? 'Virtual network'))->limit(128, '')->toString();
                $resourceGroup = str((string) ($subnet['resource_group'] ?? ''))->limit(90, '')->toString();
                $prefix = str((string) ($subnet['address_prefix'] ?? ''))->limit(64, '')->toString();
                $context = collect([$resourceGroup, $vnet, $prefix])->filter()->implode(' · ');

                return [
                    'id' => str((string) $subnet['id'])->limit(1000, '')->toString(),
                    'name' => $name,
                    'vnet_name' => $vnet,
                    'resource_group' => $resourceGroup,
                    'address_prefix' => $prefix,
                    'label' => $name.($context ? ' — '.$context : ''),
                ];
            })
            ->sortBy(fn ($option) => strtolower(implode('|', [
                $option['resource_group'], $option['vnet_name'], $option['name'],
            ])), SORT_NATURAL)
            ->values()
            ->all();

        return response()->json(['data' => $options]);
    }

    public function securityGroups(Request $request, CloudAccount $account, CloudWorker $worker)
    {
        abort_unless($account->enabled && $account->provider === 'aws', 404);
        $data = $request->validate([
            'region' => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
        ]);

        try {
            $groups = $worker->listSecurityGroups($account, $data['region'] ?? null);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'AWS security groups could not be loaded. Check the cloud connection and try again.',
                'data' => [],
            ], 502);
        }

        $routerGroups = collect([
            data_get($account->connectivity_config, 'router_security_group_id'),
            data_get($account->connectivity_state, 'router_security_group_id'),
            data_get($account->connectivity_state, 'security_group_id'),
        ])->filter()->map(fn ($value) => strtolower(trim((string) $value)))->all();
        $configuredWorkload = strtolower(trim((string) data_get($account->settings, 'aws_workload_security_group_id')));

        $options = collect($groups)
            ->filter(fn ($group) => is_array($group)
                && isset($group['id'])
                && preg_match('/^sg-[a-f0-9]{8,17}$/', (string) $group['id']))
            ->reject(fn ($group) => in_array(strtolower((string) $group['id']), $routerGroups, true))
            ->take(500)
            ->map(function ($group) use ($configuredWorkload) {
                $id = (string) $group['id'];
                $name = str((string) ($group['name'] ?? $id))->limit(128, '')->toString();
                $vpc = str((string) ($group['vpc_id'] ?? ''))->limit(64, '')->toString();
                $description = str((string) ($group['description'] ?? ''))->limit(128, '')->toString();
                $recommended = $configuredWorkload !== '' && strtolower($id) === $configuredWorkload;
                $context = collect([$id, $vpc])->filter()->implode(' · ');

                return [
                    'id' => $id,
                    'name' => $name,
                    'vpc_id' => $vpc,
                    'description' => $description,
                    'recommended' => $recommended,
                    'label' => $name.($context ? ' — '.$context : '').($recommended ? ' (configured workload SG)' : ''),
                ];
            })
            ->sortByDesc('recommended')
            ->values()
            ->all();

        return response()->json(['data' => $options]);
    }

    public function machineTypes(Request $request, CloudAccount $account, CloudWorker $worker)
    {
        abort_unless($account->enabled && $account->provider === 'gcp', 404);
        $data = $request->validate([
            'region' => ['required', 'string', 'max:32', 'regex:/^[a-z]+-[a-z0-9]+\d$/'],
            'zone' => ['required', 'string', 'max:40', 'regex:/^[a-z]+-[a-z0-9]+\d-[a-z]$/'],
        ]);
        abort_unless(str_starts_with($data['zone'], $data['region'].'-'), 422);

        try {
            $sizes = $worker->vmSizes($account, $data['region'], $data['zone']);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'GCP machine types could not be loaded. Check the cloud connection and try again.',
                'data' => [],
            ], 502);
        }

        $approved = $this->gcpMachineTypes();
        $options = collect($sizes)->filter(fn ($size) => is_array($size)
            && in_array($size['name'] ?? null, $approved, true))
            ->map(fn ($size) => [
                'name' => $size['name'],
                'vcpus' => $size['vcpus'] ?? null,
                'memory_gb' => $size['memory_gb'] ?? null,
                'label' => $size['name'].' — '.collect([
                    isset($size['vcpus']) ? $size['vcpus'].' vCPU' : null,
                    isset($size['memory_gb']) ? $size['memory_gb'].' GiB' : null,
                ])->filter()->implode(' · '),
            ])->sortBy(fn ($size) => array_search($size['name'], $approved, true))->values()->all();

        return response()->json(['data' => $options]);
    }

    public function show(IacDeployment $deployment)
    {
        $deployment->load([
            'cloudAccount:id,name,provider',
            'blueprint:id,label,version',
            'creator:id,name',
            'runs.starter:id,name',
            'runs.approver:id,name',
            'runs.rejecter:id,name',
            'resources',
            'virtualMachine:id,iac_deployment_id,name,external_id,status',
        ]);

        return view('opentofu.show', [
            'deployment' => $deployment,
            'canPlan' => request()->user()->hasPermission('iac.plan'),
            'canApply' => request()->user()->hasPermission('iac.apply'),
            'canDestroy' => request()->user()->hasPermission('iac.destroy')
                && request()->user()->hasPermission('iac.apply'),
        ]);
    }

    public function validateDeployment(
        Request $request,
        IacDeployment $deployment,
        IacDeploymentManager $manager,
    ) {
        $outcome = $manager->validate($deployment, $request->user());

        if ($outcome['ok']) {
            return redirect()->route('opentofu.show', $deployment)
                ->with('success', 'OpenTofu validation completed successfully.');
        }

        if ($outcome['conflict']) {
            return redirect()->route('opentofu.show', $deployment)
                ->with('error', 'Deployment currently has another infrastructure operation in progress.');
        }

        return redirect()->route('opentofu.show', $deployment)
            ->with('error', $outcome['transport_error']
                ? 'The OpenTofu worker could not complete validation. The failed run was recorded.'
                : 'OpenTofu rejected the controlled configuration. Review the recorded diagnostics.');
    }

    public function planDeployment(
        Request $request,
        IacDeployment $deployment,
        IacDeploymentManager $manager,
    ) {
        $outcome = $manager->plan($deployment, $request->user());

        if ($outcome['ok']) {
            return redirect()->route('opentofu.show', $deployment)
                ->with('success', 'Saved OpenTofu plan generated and ready for review.');
        }

        if ($outcome['conflict']) {
            return redirect()->route('opentofu.show', $deployment)
                ->with('error', 'Deployment currently has another infrastructure operation in progress.');
        }

        return redirect()->route('opentofu.show', $deployment)
            ->with('error', $outcome['transport_error']
                ? 'The OpenTofu worker could not generate a plan. The failed run was recorded.'
                : 'OpenTofu could not generate a saved plan. Review the recorded diagnostics.');
    }

    public function detectDrift(
        Request $request,
        IacDeployment $deployment,
        IacDeploymentManager $manager,
    ) {
        try {
            $outcome = $manager->drift($deployment, $request->user());
        } catch (\InvalidArgumentException $exception) {
            return redirect()->route('opentofu.show', $deployment)
                ->with('error', $exception->getMessage());
        }

        if ($outcome['conflict']) {
            return redirect()->route('opentofu.show', $deployment)
                ->with('error', 'Deployment currently has another infrastructure operation in progress.');
        }
        if (! $outcome['ok']) {
            return redirect()->route('opentofu.show', $deployment)
                ->with('error', $outcome['transport_error']
                    ? 'The OpenTofu worker could not complete the drift check. The failed run was recorded.'
                    : 'OpenTofu could not determine drift. Review the recorded diagnostics.');
        }

        return redirect()->route('opentofu.show', $deployment)
            ->with($outcome['drift_status'] === 'drifted' ? 'warning' : 'success',
                $outcome['drift_status'] === 'drifted'
                    ? 'OpenTofu detected infrastructure drift. Review the differences; no changes were applied.'
                    : 'Drift check complete. The applied infrastructure matches the controlled configuration.');
    }

    public function destroyPlan(
        Request $request,
        IacDeployment $deployment,
        IacDeploymentManager $manager,
    ) {
        abort_unless($request->user()->hasPermission('iac.apply'), 403);
        try {
            $outcome = $manager->destroyPlan($deployment, $request->user());
        } catch (\InvalidArgumentException $exception) {
            return redirect()->route('opentofu.show', $deployment)->with('error', $exception->getMessage());
        }

        return redirect()->route('opentofu.show', $deployment)
            ->with($outcome['ok'] ? 'warning' : 'error', $outcome['ok']
                ? 'Destroy plan generated. Review every resource carefully; nothing has been deleted.'
                : ($outcome['conflict']
                    ? 'Deployment currently has another infrastructure operation in progress.'
                    : 'OpenTofu could not generate a valid destroy plan. No resources were changed.'));
    }

    public function approveDestroy(
        Request $request,
        IacDeployment $deployment,
        IacRun $plan,
        IacDeploymentManager $manager,
    ) {
        abort_unless($request->user()->hasPermission('iac.apply'), 403);
        abort_unless($plan->iac_deployment_id === $deployment->id && $plan->operation === 'destroy_plan', 404);
        $request->validate([
            'confirmed_name' => ['required', Rule::in([$deployment->name])],
        ], ['confirmed_name.in' => 'Type the exact deployment name to confirm destruction.']);
        $outcome = $manager->approveDestroy($deployment, $plan, $request->user());

        return redirect()->route('opentofu.show', $deployment)
            ->with($outcome['ok'] ? 'warning' : 'error', $outcome['ok']
                ? 'Destroy approved. The exact encrypted destroy plan has been queued.'
                : $outcome['message']);
    }

    public function updateAndReplan(
        Request $request,
        IacDeployment $deployment,
        IacDeploymentManager $manager,
        CloudWorker $worker,
    ) {
        abort_unless($deployment->module_key === 'azure/linux_vm', 422);
        $data = $request->validate([
            'size' => ['required', Rule::in($this->azureLinuxVmSizes())],
        ]);
        $inputs = [...($deployment->inputs ?? []), 'size' => $data['size']];

        try {
            $preflight = $worker->preflight($deployment->cloudAccount, [
                'location' => $inputs['region'],
                'resource_group' => $inputs['resource_group_name'],
                'size' => $inputs['size'],
                'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
                'subnet_id' => $inputs['subnet_id'],
                'public_ip' => (bool) ($inputs['associate_public_ip'] ?? false),
                'ingress' => [],
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('opentofu.show', $deployment)
                ->with('error', 'Azure preflight could not verify the replacement configuration. No values were changed.');
        }
        if (! ($preflight['ok'] ?? false)) {
            $failures = collect($preflight['checks'] ?? [])->where('status', 'fail')
                ->pluck('message')->filter()->take(5)->implode(' ');

            return redirect()->route('opentofu.show', $deployment)
                ->with('error', $failures ?: 'Azure rejected the replacement configuration during preflight.');
        }

        try {
            $deployment = $manager->updateInputs($deployment, $request->user(), $inputs);
        } catch (Throwable $exception) {
            return redirect()->route('opentofu.show', $deployment)
                ->with('error', $exception->getMessage());
        }
        $outcome = $manager->plan($deployment, $request->user());

        return redirect()->route('opentofu.show', $deployment)
            ->with($outcome['ok'] ? 'success' : 'error', $outcome['ok']
                ? 'Deployment inputs updated and a replacement saved plan generated for review.'
                : 'The values were saved, but OpenTofu could not generate a replacement plan. Review the recorded diagnostics.');
    }

    public function approvePlan(
        Request $request,
        IacDeployment $deployment,
        IacRun $plan,
        IacDeploymentManager $manager,
    ) {
        abort_unless($plan->iac_deployment_id === $deployment->id, 404);
        if ($plan->destroy_count > 0 || $plan->replace_count > 0) {
            abort_unless($request->user()->hasPermission('iac.destroy'), 403);
        }
        $validated = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);
        $outcome = $manager->approve($deployment, $plan, $request->user(), comment: $validated['comment'] ?? null);

        return redirect()->route('opentofu.show', $deployment)
            ->with($outcome['ok'] ? 'success' : 'error', $outcome['ok']
                ? 'Plan approved. The exact saved plan has been queued for apply.'
                : $outcome['message']);
    }

    public function rejectPlan(
        Request $request,
        IacDeployment $deployment,
        IacRun $plan,
        IacDeploymentManager $manager,
    ) {
        abort_unless($plan->iac_deployment_id === $deployment->id, 404);
        $validated = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);
        $outcome = $manager->reject($deployment, $plan, $request->user(), $validated['comment'] ?? null);

        return redirect()->route('opentofu.show', $deployment)
            ->with($outcome['ok'] ? 'success' : 'error', $outcome['ok']
                ? 'Saved plan rejected. No infrastructure changes were made.'
                : $outcome['message']);
    }

    private function deploymentRules(Request $request): array
    {
        return [
            'cloud_account_id' => [
                'required', 'integer',
                Rule::exists('cloud_accounts', 'id')->where(fn ($query) => $query
                    ->where('enabled', true)
                    ->whereIn('provider', ['azure', 'aws', 'gcp'])),
            ],
            'name' => [
                'required', 'string', 'min:3', 'max:128',
                'regex:/^[A-Za-z0-9][A-Za-z0-9 _.-]*$/',
                Rule::unique('iac_deployments', 'name')->where(
                    fn ($query) => $query->where('cloud_account_id', $request->input('cloud_account_id')),
                ),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'module_key' => ['required', Rule::in(['core/validation', 'core/test-resource', 'aws/linux_vm', 'azure/linux_vm', 'gcp/linux_vm'])],
            'module_version' => ['required', Rule::in(['1.0.0'])],
            'inputs' => ['required_if:module_key,aws/linux_vm,azure/linux_vm,gcp/linux_vm', 'nullable', 'array:project_id,region,zone,resource_group_name,name,instance_type,size,machine_type,image,subnet_id,subnetwork,security_group_id,key_name,service_account_email,ssh_key_reference,disk_encryption_key,associate_public_ip,root_volume_gb,tags,labels'],
            'inputs.project_id' => ['required_if:module_key,gcp/linux_vm', 'string', 'max:30', 'regex:/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/'],
            'inputs.region' => ['required_if:module_key,aws/linux_vm,azure/linux_vm,gcp/linux_vm', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
            'inputs.zone' => ['required_if:module_key,gcp/linux_vm', 'string', 'max:40', 'regex:/^[a-z]+-[a-z0-9]+\d-[a-z]$/'],
            'inputs.resource_group_name' => ['required_if:module_key,azure/linux_vm', 'string', 'max:90', 'regex:/^[A-Za-z0-9_().-]+$/'],
            'inputs.name' => ['required_if:module_key,aws/linux_vm,azure/linux_vm,gcp/linux_vm', 'string', 'min:3', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*[A-Za-z0-9]$/'],
            'inputs.instance_type' => ['required_if:module_key,aws/linux_vm', Rule::in(['t4g.nano', 't4g.micro', 't4g.small', 't4g.medium', 't3.nano', 't3.micro', 't3.small'])],
            'inputs.size' => ['required_if:module_key,azure/linux_vm', Rule::in($this->azureLinuxVmSizes())],
            'inputs.machine_type' => ['required_if:module_key,gcp/linux_vm', Rule::in($this->gcpMachineTypes())],
            'inputs.image' => ['required_if:module_key,aws/linux_vm,azure/linux_vm,gcp/linux_vm', Rule::in(['ubuntu-24.04'])],
            'inputs.subnet_id' => ['required_if:module_key,aws/linux_vm,azure/linux_vm', 'string', 'max:1000', 'regex:/^(?:subnet-[a-f0-9]{8,17}|\/subscriptions\/[^\/]+\/resourceGroups\/[^\/]+\/providers\/Microsoft\.Network\/virtualNetworks\/[^\/]+\/subnets\/[^\/]+)$/i'],
            'inputs.security_group_id' => ['required_if:module_key,aws/linux_vm', 'regex:/^sg-[a-f0-9]{8,17}$/'],
            'inputs.key_name' => ['required_if:module_key,aws/linux_vm', 'string', 'min:3', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*[A-Za-z0-9]$/'],
            'inputs.subnetwork' => ['required_if:module_key,gcp/linux_vm', 'string', 'max:1000', 'regex:~^(?:https://www\.googleapis\.com/compute/(?:v1|beta)/)?projects/[a-z][a-z0-9-]{4,28}[a-z0-9]/regions/[a-z0-9-]+/subnetworks/[a-z][a-z0-9-]{0,62}$~'],
            'inputs.service_account_email' => ['required_if:module_key,gcp/linux_vm', 'string', 'max:255', 'email'],
            'inputs.ssh_key_reference' => ['required_if:module_key,azure/linux_vm,gcp/linux_vm', Rule::in(['platform-automation'])],
            'inputs.disk_encryption_key' => ['required_if:module_key,gcp/linux_vm', 'string', 'max:255', 'regex:/^projects\/[a-z][a-z0-9-]{4,28}[a-z0-9]\/locations\/[a-z0-9-]+\/keyRings\/[A-Za-z0-9_-]{1,63}\/cryptoKeys\/[A-Za-z0-9_-]{1,63}$/'],
            'inputs.associate_public_ip' => ['sometimes', 'boolean'],
            'inputs.root_volume_gb' => ['required_if:module_key,aws/linux_vm,azure/linux_vm,gcp/linux_vm', 'integer', 'between:10,2048'],
            'inputs.tags' => ['sometimes', 'array', 'max:20'],
            'inputs.tags.*' => ['string', 'max:256'],
            'inputs.labels' => ['sometimes', 'array', 'max:20'],
            'inputs.labels.*' => ['string', 'max:63', 'regex:/^(?:[a-z0-9][a-z0-9_-]{0,62})?$/'],
        ];
    }

    private function azureLinuxVmSizes(): array
    {
        return [
            'Standard_B1s', 'Standard_B2ats_v2', 'Standard_B2s', 'Standard_B2ms',
            'Standard_D2s_v3', 'Standard_D2s_v4', 'Standard_D2s_v5',
        ];
    }

    private function gcpMachineTypes(): array
    {
        return ['e2-micro', 'e2-small', 'e2-medium', 'e2-standard-2'];
    }
}
