<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Models\CloudAccount;
use App\Models\IacDeployment;
use App\Models\IacRun;
use App\Services\IacDeploymentManager;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IacDeploymentController extends Controller
{
    public function store(Request $request, IacDeploymentManager $manager)
    {
        $this->requirePermission($request, 'iac.plan');
        $data = $request->validate([
            'cloud_account_id' => [
                'required', 'integer',
                Rule::exists('cloud_accounts', 'id')->where(fn ($query) => $query
                    ->where('enabled', true)
                    ->whereIn('provider', ['azure', 'aws', 'gcp'])),
            ],
            'blueprint_id' => ['nullable', 'integer', 'exists:blueprints,id'],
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
            'inputs' => ['nullable', 'array:project_id,region,zone,resource_group_name,name,instance_type,size,machine_type,image,subnet_id,subnetwork,security_group_id,key_name,service_account_email,ssh_key_reference,disk_encryption_key,associate_public_ip,root_volume_gb,tags,labels'],
            'inputs.project_id' => ['required_if:module_key,gcp/linux_vm', 'string', 'max:30', 'regex:/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/'],
            'inputs.region' => ['required_if:module_key,aws/linux_vm,azure/linux_vm,gcp/linux_vm', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
            'inputs.zone' => ['required_if:module_key,gcp/linux_vm', 'string', 'max:40', 'regex:/^[a-z]+-[a-z0-9]+\d-[a-z]$/'],
            'inputs.resource_group_name' => ['required_if:module_key,azure/linux_vm', 'string', 'max:90', 'regex:/^[A-Za-z0-9_().-]+$/'],
            'inputs.name' => ['required_if:module_key,aws/linux_vm,azure/linux_vm,gcp/linux_vm', 'string', 'min:3', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*[A-Za-z0-9]$/'],
            'inputs.instance_type' => ['required_if:module_key,aws/linux_vm', Rule::in(['t4g.nano', 't4g.micro', 't4g.small', 't4g.medium', 't3.nano', 't3.micro', 't3.small'])],
            'inputs.size' => ['required_if:module_key,azure/linux_vm', Rule::in(['Standard_B1s', 'Standard_B2s', 'Standard_B2ms', 'Standard_D2s_v3', 'Standard_D2s_v4', 'Standard_D2s_v5'])],
            'inputs.machine_type' => ['required_if:module_key,gcp/linux_vm', Rule::in(['e2-micro', 'e2-small', 'e2-medium', 'e2-standard-2'])],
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
            'files' => ['prohibited'],
            'hcl' => ['prohibited'],
            'command' => ['prohibited'],
        ]);

        if (! in_array($data['module_key'], ['aws/linux_vm', 'azure/linux_vm', 'gcp/linux_vm'], true) && ! empty($data['inputs'])) {
            throw ValidationException::withMessages(['inputs' => 'This controlled module does not accept inputs.']);
        }
        $account = CloudAccount::findOrFail($data['cloud_account_id']);
        $moduleProvider = str($data['module_key'])->before('/')->toString();
        if (in_array($moduleProvider, ['aws', 'azure', 'gcp'], true) && $account->provider !== $moduleProvider) {
            throw ValidationException::withMessages(['cloud_account_id' => 'The selected Linux VM module requires a matching cloud account.']);
        }
        if (in_array($data['module_key'], ['aws/linux_vm', 'azure/linux_vm', 'gcp/linux_vm'], true) && ! $account->groups()->exists()) {
            throw ValidationException::withMessages(['cloud_account_id' => 'The cloud account needs a VM group before OpenTofu resources can be linked to inventory.']);
        }
        if ($data['module_key'] === 'azure/linux_vm' && (! preg_match('/^[a-z][a-z0-9-]{2,62}$/', $data['inputs']['name']) || (int) $data['inputs']['root_volume_gb'] < 30)) {
            throw ValidationException::withMessages(['inputs' => 'Azure VM inputs do not meet the controlled naming and disk requirements.']);
        }
        if ($data['module_key'] === 'azure/linux_vm'
            && ! str_starts_with(strtolower($data['inputs']['subnet_id']), '/subscriptions/'.strtolower((string) $account->subscription_id).'/')) {
            throw ValidationException::withMessages(['inputs.subnet_id' => 'The Azure subnet must belong to the selected subscription.']);
        }
        if ($data['module_key'] === 'gcp/linux_vm') {
            $projectId = strtolower((string) ($account->settings['gcp_project_id'] ?? ''));
            $serviceAccount = strtolower((string) ($account->settings['gcp_service_account_email'] ?? ''));
            $diskEncryptionKey = (string) ($account->settings['gcp_disk_encryption_key'] ?? '');
            $normalizedSubnet = preg_replace('~^https://www\.googleapis\.com/compute/(?:v1|beta)/~', '', $data['inputs']['subnetwork']);
            $expectedSubnetPrefix = 'projects/'.$projectId.'/regions/'.$data['inputs']['region'].'/subnetworks/';
            if ($data['inputs']['project_id'] !== $projectId
                || $data['inputs']['service_account_email'] !== $serviceAccount
                || $data['inputs']['disk_encryption_key'] !== $diskEncryptionKey
                || ! str_starts_with($data['inputs']['zone'], $data['inputs']['region'].'-')
                || ! is_string($normalizedSubnet)
                || ! str_starts_with($normalizedSubnet, $expectedSubnetPrefix)) {
                throw ValidationException::withMessages(['inputs' => 'GCP inputs must belong to the selected project, region, service account and customer-managed disk key.']);
            }
        }

        $deployment = $manager->create($request->user(), $data);

        return response()->json(['data' => $this->deploymentPayload($deployment)], 201);
    }

    public function show(Request $request, IacDeployment $deployment)
    {
        $this->requirePermission($request, 'iac.view');

        return response()->json(['data' => $this->deploymentPayload($deployment->load('cloudAccount:id,name,provider'))]);
    }

    public function runs(Request $request, IacDeployment $deployment)
    {
        $this->requirePermission($request, 'iac.view');

        return response()->json(['data' => $deployment->runs()->paginate(50)]);
    }

    public function validateDeployment(Request $request, IacDeployment $deployment, IacDeploymentManager $manager)
    {
        $this->requirePermission($request, 'iac.plan');
        $outcome = $manager->validate($deployment, $request->user());
        $message = $outcome['conflict']
            ? 'Deployment currently has another infrastructure operation in progress.'
            : ($outcome['transport_error'] ? 'OpenTofu validation could not be completed.' : null);

        return response()->json(
            array_filter(['message' => $message, 'data' => $outcome['run']]),
            $outcome['conflict'] ? 409 : ($outcome['transport_error'] ? 502 : ($outcome['ok'] ? 200 : 422)),
        );
    }

    public function plan(Request $request, IacDeployment $deployment, IacDeploymentManager $manager)
    {
        $this->requirePermission($request, 'iac.plan');
        $outcome = $manager->plan($deployment, $request->user());
        $message = $outcome['conflict']
            ? 'Deployment currently has another infrastructure operation in progress.'
            : ($outcome['transport_error'] ? 'OpenTofu planning could not be completed.' : null);

        return response()->json(
            array_filter(['message' => $message, 'data' => $outcome['run']]),
            $outcome['conflict'] ? 409 : ($outcome['transport_error'] ? 502 : ($outcome['ok'] ? 200 : 422)),
        );
    }

    public function detectDrift(Request $request, IacDeployment $deployment, IacDeploymentManager $manager)
    {
        $this->requirePermission($request, 'iac.plan');
        try {
            $outcome = $manager->drift($deployment, $request->user());
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
        $message = $outcome['conflict']
            ? 'Deployment currently has another infrastructure operation in progress.'
            : ($outcome['transport_error'] ? 'OpenTofu drift detection could not be completed.' : null);

        return response()->json(
            array_filter([
                'message' => $message,
                'drift_status' => $outcome['drift_status'],
                'data' => $outcome['run'],
            ]),
            $outcome['conflict'] ? 409 : ($outcome['transport_error'] ? 502 : ($outcome['ok'] ? 200 : 422)),
        );
    }

    public function destroyPlan(Request $request, IacDeployment $deployment, IacDeploymentManager $manager)
    {
        $this->requirePermission($request, 'iac.destroy');
        $this->requirePermission($request, 'iac.apply');
        try {
            $outcome = $manager->destroyPlan($deployment, $request->user());
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(
            ['data' => $outcome['run']],
            $outcome['conflict'] ? 409 : ($outcome['transport_error'] ? 502 : ($outcome['ok'] ? 200 : 422)),
        );
    }

    public function approveDestroy(Request $request, IacRun $plan, IacDeploymentManager $manager)
    {
        $this->requirePermission($request, 'iac.destroy');
        $this->requirePermission($request, 'iac.apply');
        $deployment = $plan->deployment()->firstOrFail();
        $request->validate(['confirmed_name' => ['required', Rule::in([$deployment->name])]]);
        $outcome = $manager->approveDestroy($deployment, $plan, $request->user());

        return response()->json(
            array_filter(['message' => $outcome['message'], 'data' => $outcome['run']]),
            $outcome['ok'] ? 202 : 409,
        );
    }

    public function approve(Request $request, IacRun $plan, IacDeploymentManager $manager)
    {
        $this->requirePermission($request, 'iac.apply');
        if ($plan->destroy_count > 0 || $plan->replace_count > 0) {
            $this->requirePermission($request, 'iac.destroy');
        }
        $deployment = $plan->deployment()->firstOrFail();
        $validated = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);
        $outcome = $manager->approve($deployment, $plan, $request->user(), comment: $validated['comment'] ?? null);

        return response()->json(
            array_filter(['message' => $outcome['message'], 'data' => $outcome['run']]),
            $outcome['ok'] ? 202 : 409,
        );
    }

    public function reject(Request $request, IacRun $plan, IacDeploymentManager $manager)
    {
        $this->requirePermission($request, 'iac.plan');
        $deployment = $plan->deployment()->firstOrFail();
        $validated = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);
        $outcome = $manager->reject($deployment, $plan, $request->user(), $validated['comment'] ?? null);

        return response()->json(
            array_filter(['message' => $outcome['message']]),
            $outcome['ok'] ? 200 : 409,
        );
    }

    private function requirePermission(Request $request, string $permission): void
    {
        $token = $request->attributes->get('api_token');
        abort_unless(
            $request->user()?->hasPermission($permission)
                && $token instanceof ApiToken
                && $token->hasPermission($permission),
            403,
        );
    }

    private function deploymentPayload(IacDeployment $deployment): array
    {
        return $deployment->only([
            'id', 'cloud_account_id', 'blueprint_id', 'name', 'description',
            'execution_engine', 'cloud_provider', 'module_key', 'module_version',
            'state_backend_type', 'status', 'inputs',
            'configuration_hash', 'last_successful_run_id', 'created_by',
            'created_at', 'updated_at',
        ]);
    }
}
