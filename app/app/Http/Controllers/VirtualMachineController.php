<?php

namespace App\Http\Controllers;

use App\Enums\GroupRole;
use App\Enums\JobStatus;
use App\Jobs\ProvisionVirtualMachine;
use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\CloudTarget;
use App\Models\RequestSnapshot;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Models\VmSchedule;
use App\Services\BlueprintCatalogueAccess;
use App\Services\BlueprintMaintenanceService;
use App\Services\BlueprintWorkflowValidator;
use App\Services\BuildPreflight;
use App\Services\CostEstimateService;
use App\Services\DriftService;
use App\Services\HyperVClient;
use App\Services\IdempotencyService;
use App\Services\NotificationService;
use App\Services\VirtualMachineInventorySynchronizer;
use App\Services\VmSizeCatalog;
use App\Support\Audit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class VirtualMachineController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', VirtualMachine::class);
        $groupIds = $request->user()->visibleVmGroupIds(); // null = see all
        $isAdmin = $groupIds === null;

        $tab = $request->string('tab', 'running')->toString();

        $query = VirtualMachine::with(['group', 'owner', 'cloudAccount', 'cloudTarget']);
        if (! $isAdmin) {
            $query->whereIn('vm_group_id', $groupIds ?? []);
        }

        $virtualMachines = (clone $query)
            ->when($tab === 'running', fn ($q) => $q->whereIn('status', ['running', 'starting', 'stopped', 'stopping', 'restarting']))
            ->when($tab === 'planned', fn ($q) => $q->whereNotIn('status', ['running', 'starting', 'stopped', 'stopping', 'restarting', 'deleted', 'terminated', 'deleting', 'removed']))
            ->when($tab === 'deleted', fn ($q) => $q->whereIn('status', ['deleted', 'terminated', 'deleting', 'removed']))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        $counts = [
            'running' => (clone $query)->whereIn('status', ['running', 'starting', 'stopped', 'stopping', 'restarting'])->count(),
            'planned' => (clone $query)->whereNotIn('status', ['running', 'starting', 'stopped', 'stopping', 'restarting', 'deleted', 'terminated', 'deleting', 'removed'])->count(),
            'deleted' => (clone $query)->whereIn('status', ['deleted', 'terminated', 'deleting', 'removed'])->count(),
        ];

        return view('virtual-machines.index', compact('virtualMachines', 'tab', 'counts'));
    }

    public function resync(Request $request, VirtualMachineInventorySynchronizer $synchronizer)
    {
        $this->authorize('viewAny', CloudAccount::class);

        $totals = ['imported' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => 0, 'discovered' => 0];
        $errors = [];

        CloudAccount::query()
            ->where('enabled', true)
            ->whereIn('provider', ['azure', 'aws', 'gcp'])
            ->orderBy('id')
            ->each(function (CloudAccount $account) use ($synchronizer, $request, &$totals, &$errors): void {
                try {
                    $result = $synchronizer->sync($account, $request->user()->id);
                    foreach ($totals as $key => $value) {
                        $totals[$key] += $result[$key];
                    }
                } catch (\Throwable $exception) {
                    $errors[] = "{$account->name}: {$exception->getMessage()}";
                }
            });

        $message = "Inventory resynced: {$totals['imported']} added, {$totals['updated']} updated, {$totals['removed']} removed.";
        if ($totals['skipped'] > 0) {
            $message .= " {$totals['skipped']} skipped because the cloud account has no VM group.";
        }

        if ($errors !== []) {
            return back()
                ->with('warning', $message)
                ->with('error', 'Some accounts could not be synced: '.implode(' ', $errors));
        }

        return back()->with('success', $message);
    }

    public function create(Request $request, BlueprintCatalogueAccess $catalogueAccess)
    {
        $blueprint = null;
        $defaults = [];
        if ($request->filled('blueprint')) {
            $blueprint = Blueprint::where('name', $request->query('blueprint'))->firstOrFail();
            $selectedVersion = $blueprint->requestableVersion();
            if (! $selectedVersion) {
                return redirect()->route('blueprints.show', $blueprint)
                    ->with('warning', 'This blueprint must be validated and published before it can be requested.');
            }
            if ($selectedVersion->approved_review_id || $blueprint->status === 'draft') {
                foreach ($selectedVersion->schema['properties'] ?? [] as $key => $property) {
                    $defaults[$key] = $selectedVersion->defaults[$key] ?? $property['default'] ?? null;
                }
                $defaults = array_replace($defaults, $selectedVersion->defaults ?? []);
            } else {
                $defaults = $blueprint->defaultInputs();
            }
            $defaults['size'] ??= $defaults['instance_type'] ?? null;
            $defaults['os_disk_gb'] ??= $defaults['root_volume_gb'] ?? null;
            $defaults['public_ip'] ??= $defaults['associate_public_ip'] ?? false;
        }

        $groups = $request->user()->isAdministrator()
            ? VmGroup::query()
            : $request->user()->vmGroups()
                ->wherePivotIn('role', [GroupRole::Owner->value, GroupRole::Member->value]);
        $groups = $groups->with('cloudAccount')
            ->whereHas('cloudAccount', fn ($query) => $query
                ->where('enabled', true)
                ->when($blueprint, fn ($accountQuery) => $accountQuery->where('provider', $blueprint->provider)))
            ->orderBy('name')
            ->get()
            ->when($blueprint, fn ($items) => $items
                ->filter(fn (VmGroup $group) => $catalogueAccess->canConsume($blueprint, $group, $request->user()))
                ->values());

        // Hyper-V and other agent-based targets are provisioned through the
        // Infrastructure Target flow rather than a VM group.
        $hypervTargets = $request->user()->isAdministrator()
            ? CloudTarget::query()
                ->whereHas('providerType', fn ($q) => $q->where('driver', 'hyperv'))
                ->where('enabled', true)
                ->orderBy('name')
                ->get()
            : collect();

        abort_if(
            $groups->isEmpty() && $hypervTargets->isEmpty(),
            403,
            $blueprint
                ? "You are not a build member of an enabled {$blueprint->provider} VM group."
                : 'You are not a build member of an enabled VM group or infrastructure target.'
        );

        $selectedGroupId = $request->integer('group') ?: null;
        $usesControlledAwsImage = $this->usesControlledAwsImage($blueprint?->requestableVersion()?->workflow_definition);

        return view('virtual-machines.create', compact('groups', 'blueprint', 'defaults', 'hypervTargets', 'selectedGroupId', 'usesControlledAwsImage'));
    }

    /**
     * Create a VM scoped to a specific cloud provider from the URL.
     * e.g. /virtual-machines/aws/create?blueprint=linux-web-server
     */
    public function createByProvider(Request $request, string $provider, BlueprintCatalogueAccess $catalogueAccess)
    {
        // Map URL-friendly names to internal provider keys
        $provider = strtolower($provider);
        $provider = match ($provider) {
            'aws' => 'aws',
            'azure' => 'azure',
            'gcp' => 'gcp',
            'mock' => 'mock',
            default => null,
        };
        if (! $provider) {
            abort(404);
        }

        // Set provider on the request so the regular create logic sees it
        $request->merge(['provider' => $provider]);

        return $this->create($request, $catalogueAccess);
    }

    public function storeHyperV(Request $request)
    {
        $data = $request->validate([
            'cloud_target_id' => ['required', 'exists:cloud_targets,id'],
            'name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9_\-. ]{0,62}$/'],
            'generation' => ['required', 'integer', 'in:1,2'],
            'cpu_count' => ['required', 'integer', 'min:1', 'max:64'],
            'memory_mb' => ['required', 'integer', 'min:256', 'max:1048576'],
            'disk_size_gb' => ['required', 'integer', 'min:5', 'max:65536'],
            'switch_name' => ['required', 'string', 'max:100'],
            'start_after_create' => ['nullable', 'boolean'],
        ]);

        $target = CloudTarget::findOrFail($data['cloud_target_id']);
        abort_unless($target->providerType->driver === 'hyperv', 422, 'This infrastructure target does not support VM creation.');

        try {
            $created = (new HyperVClient($target))->createVm([
                'name' => $data['name'],
                'generation' => (int) $data['generation'],
                'cpu_count' => (int) $data['cpu_count'],
                'memory_mb' => (int) $data['memory_mb'],
                'disk_size_gb' => (int) $data['disk_size_gb'],
                'switch_name' => $data['switch_name'],
                'iso_id' => null,
                'start_after_create' => (bool) ($data['start_after_create'] ?? false),
            ]);
        } catch (\Throwable $e) {
            return redirect()->route('virtual-machines.create')
                ->with('error', "VM creation failed: {$e->getMessage()}");
        }

        // Record the VM in the canonical inventory so it appears in /virtual-machines.
        $externalId = $created['provider_id'] ?? null;
        if ($externalId) {
            VirtualMachine::updateOrCreate(
                ['cloud_target_id' => $target->id, 'external_id' => $externalId],
                [
                    'vm_group_id' => null,
                    'cloud_account_id' => null,
                    'owner_user_id' => $request->user()->id,
                    'name' => $created['name'] ?? $data['name'],
                    'provider' => 'hyperv',
                    'status' => $this->hyperVStateToStatus($created['state'] ?? 'Off'),
                    'origin' => 'discovered',
                    'region' => $target->region ?? 'local',
                    'resource_group_name' => $target->name,
                    'size' => trim("{$data['cpu_count']} vCPU / ".round($data['memory_mb'] / 1024, 1).' GB'),
                    'image' => null,
                    'observed_state' => $created,
                    'last_synced_at' => now(),
                    'last_discovered_at' => now(),
                ],
            );
        }

        $target->update([
            'resource_count' => VirtualMachine::where('cloud_target_id', $target->id)->where('status', '!=', 'deleted')->count(),
            'last_sync_at' => now(),
        ]);

        Audit::record('cloud_target.vm_created', $target, null, ['name' => $data['name']]);

        return redirect()->route('virtual-machines.index')
            ->with('success', "VM '{$data['name']}' created on {$target->name}.");
    }

    private function hyperVStateToStatus(string $state): string
    {
        return match (strtolower($state)) {
            'running' => 'running',
            'off' => 'stopped',
            'starting' => 'starting',
            'stopping' => 'stopping',
            'paused' => 'paused',
            'saved' => 'stopped',
            default => 'stopped',
        };
    }

    public function store(Request $request, VmSizeCatalog $sizeCatalog, BuildPreflight $preflight, IdempotencyService $idempotency, CostEstimateService $costService, BlueprintCatalogueAccess $catalogueAccess)
    {
        $data = $request->validate([
            'vm_group_id' => ['required', 'exists:vm_groups,id'],
            'blueprint_id' => ['nullable', 'exists:blueprints,id'],
            'blueprint_version_id' => ['nullable', 'integer'],
            'bundle_checksum' => ['nullable', 'string', 'size:64'],
            'name' => ['required', 'regex:/^[a-z][a-z0-9-]{2,62}$/'],
            'size' => ['required', 'string', 'max:100'],
            'image' => ['required', 'string', 'max:255'],
            'os_disk_gb' => ['required', 'integer', 'min:1', 'max:2048'],
            'subnet_id' => ['nullable', 'string', 'max:1000'],
            'subnet_id_manual' => ['nullable', 'string', 'max:1000'],
            'public_ip' => ['nullable', 'boolean'],
            'run_ansible' => ['nullable', 'boolean'],
        ]);

        $blueprint = isset($data['blueprint_id']) ? Blueprint::find($data['blueprint_id']) : null;
        if ($blueprint && ! $blueprint->isRequestable()) {
            throw ValidationException::withMessages(['blueprint_id' => 'Only published blueprints can be requested.']);
        }
        $blueprintVersion = $blueprint?->requestableVersion();
        $governed = $blueprintVersion?->approved_review_id !== null;
        if ($governed && ((isset($data['blueprint_version_id']) && (int) $data['blueprint_version_id'] !== (int) $blueprintVersion->id)
            || (isset($data['bundle_checksum']) && ! hash_equals($blueprintVersion->bundle_checksum, $data['bundle_checksum'])))) {
            throw ValidationException::withMessages(['blueprint_id' => 'The approved version changed. Reload the request form.']);
        }
        $workflowDefinition = $blueprintVersion?->workflow_definition;
        $workflowChecksum = app(BlueprintWorkflowValidator::class)->checksum($workflowDefinition);

        // Merge subnet fields: manual entry takes priority, then dropdown
        $subnetId = $data['subnet_id_manual'] ?? $data['subnet_id'] ?? null;

        $group = VmGroup::with(['cloudAccount', 'members'])->findOrFail($data['vm_group_id']);

        // Validate OS disk minimum per provider
        $osDiskMin = match ($group->cloudAccount->provider) {
            'azure' => 30,
            'aws' => 8,
            'gcp' => 10,
            default => 1,
        };
        if ((int) $data['os_disk_gb'] < $osDiskMin) {
            throw ValidationException::withMessages([
                'os_disk_gb' => "The OS disk must be at least {$osDiskMin} GB for {$group->cloudAccount->provider}.",
            ]);
        }

        $this->authorize('create', [VirtualMachine::class, $group]);
        if ($blueprint && ! $catalogueAccess->canConsume($blueprint, $group, $request->user())) {
            throw ValidationException::withMessages([
                'vm_group_id' => 'Your VM group role is not permitted to consume this Blueprint.',
            ]);
        }
        if ($this->usesControlledAwsImage($workflowDefinition) && $data['image'] !== 'ubuntu-24.04') {
            throw ValidationException::withMessages([
                'image' => 'This Blueprint requires the approved image key ubuntu-24.04, not an AMI ID.',
            ]);
        }
        if (! $group->cloudAccount->enabled) {
            throw ValidationException::withMessages(['vm_group_id' => 'The selected VM group uses a disabled cloud account.']);
        }

        if ($blueprint && $blueprint->provider !== $group->cloudAccount->provider) {
            throw ValidationException::withMessages([
                'vm_group_id' => "This {$blueprint->provider} blueprint requires a {$blueprint->provider} VM group.",
            ]);
        }
        if (blank($subnetId) && in_array($group->cloudAccount->provider, ['azure', 'aws'], true)) {
            throw ValidationException::withMessages([
                'subnet_id' => $group->cloudAccount->provider === 'aws'
                    ? 'The AWS subnet ID is required for AWS builds. Select a subnet from the dropdown.'
                    : 'The Azure subnet resource ID is required for Azure builds.',
            ]);
        }
        try {
            $availableSizes = $sizeCatalog->availableNames($group->cloudAccount, $group->region);
        } catch (RuntimeException $exception) {
            report($exception);
            $providerLabel = match ($group->cloudAccount->provider) {
                'gcp' => 'GCP machine type',
                'aws' => 'EC2 instance type',
                default => 'Azure VM size',
            };
            throw ValidationException::withMessages([
                'size' => "{$providerLabel} availability could not be verified. Please try again shortly.",
            ]);
        }
        if (! in_array($data['size'], $availableSizes, true)) {
            throw ValidationException::withMessages([
                'size' => "{$data['size']} is not available for this cloud account in {$group->region}.",
            ]);
        }
        $preflight->ensurePasses($group, [
            'size' => $data['size'],
            'image' => $data['image'],
            'subnet_id' => $subnetId,
            'public_ip' => $request->boolean('public_ip'),
            'blueprint_version' => $blueprintVersion,
        ]);

        // Check for an existing in-flight job before creating the VM record.
        // The idempotency check against the VirtualMachine happens after creation,
        // but we need a stable VM ID first.
        //
        // If a VM with the same name and cloud account already exists, reuse it
        // (this is the duplicate-submission path). Otherwise create a new one.
        $matchingVms = VirtualMachine::query()
            ->where('cloud_account_id', $group->cloud_account_id)
            ->where('name', $data['name'])
            ->limit(2)
            ->get();

        if ($matchingVms->count() > 1) {
            throw ValidationException::withMessages([
                'name' => 'Multiple inventory records use this name. Choose a unique name for a new VM.',
            ]);
        }

        $vm = $matchingVms->first();
        if ($governed && $vm && ((int) $vm->vm_group_id !== (int) $group->id || (int) $vm->blueprint_id !== (int) $blueprint->id)) {
            throw ValidationException::withMessages(['name' => 'The existing VM belongs to a different group or Blueprint.']);
        }

        if ($vm && $this->usesControlledAwsImage($workflowDefinition) && $vm->image !== $data['image']) {
            throw ValidationException::withMessages([
                'name' => 'An existing VM record with this hostname has a different image. Choose a new hostname for this request.',
            ]);
        }

        if (! $vm) {
            $desiredState = [
                'name' => $data['name'],
                'region' => $group->region,
                'size' => $data['size'],
                'image' => $data['image'],
                'os_disk_gb' => $data['os_disk_gb'],
            ];

            $vm = VirtualMachine::create([
                'vm_group_id' => $group->id,
                'cloud_account_id' => $group->cloud_account_id,
                'blueprint_id' => $data['blueprint_id'] ?? null,
                'owner_user_id' => $request->user()->id,
                'name' => $data['name'],
                'provider' => $group->cloudAccount->provider,
                'status' => 'requested',
                'region' => $group->region,
                'resource_group_name' => $group->resource_group_name,
                'size' => $data['size'],
                'image' => $data['image'],
                'os_disk_gb' => $data['os_disk_gb'],
                'network' => [
                    'subnet_id' => $subnetId,
                    'public_ip' => $request->boolean('public_ip'),
                ],
                'metadata' => ['run_ansible' => $request->boolean('run_ansible')],
                'desired_state' => $desiredState,
            ]);
        }

        // Fetch and store cost estimate
        try {
            $estimate = $costService->estimate(
                $group->cloudAccount,
                $group->region,
                $data['size'],
                (int) $data['os_disk_gb']
            );
            if ($estimate['total_monthly'] > 0) {
                $vm->update([
                    'monthly_cost_estimate' => $estimate['total_monthly'],
                    'cost_currency' => $estimate['currency'],
                    'cost_breakdown' => $estimate['breakdown'],
                ]);
            }
        } catch (\Throwable $e) {
            // Non-blocking: logging is handled inside CostEstimateService
        }

        $requiresApproval = ! $request->user()->hasPermission('jobs.approve')
            && $group->roleFor($request->user()) === GroupRole::Member->value;
        if ($governed) {
            $requiresApproval = $requiresApproval || (bool) data_get($blueprintVersion->source_bundle, 'spec.requires_approval');
        }

        $requestFingerprint = $vm->only(['name', 'region', 'resource_group_name', 'size', 'image', 'os_disk_gb', 'network', 'metadata']);
        if ($governed) {
            $requestFingerprint['blueprint_version_id'] = $blueprintVersion->id;
            $requestFingerprint['bundle_checksum'] = $blueprintVersion->bundle_checksum;
            $requestFingerprint['vm_group_id'] = $group->id;
            $requestFingerprint['cloud_account_id'] = $group->cloud_account_id;
        }

        [$job, $wasCreated] = $idempotency->firstOrCreate([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $request->user()->id,
            'action' => 'create',
            'status' => $requiresApproval ? JobStatus::PendingApproval : ($governed ? JobStatus::PendingRelease : JobStatus::Queued),
            'request' => $requestFingerprint,
        ], $requestFingerprint);

        if (! $wasCreated) {
            return redirect()->route('jobs.show', $job)->with('info', 'An equivalent build request already exists.');
        }

        $job->events()->create([
            'phase' => $requiresApproval ? 'approval' : 'queue',
            'message' => $requiresApproval ? 'Build request is awaiting approval.' : ($governed ? 'Build request is awaiting operator release.' : 'Build request queued.'),
            'progress' => 5,
            'created_at' => now(),
        ]);
        Audit::record('vm.requested', $vm, null, $vm->toArray());

        // Create an immutable request snapshot for audit and policy tracking
        RequestSnapshot::create([
            'provisioning_job_id' => $job->id,
            'virtual_machine_id' => $vm->id,
            'blueprint_id' => $data['blueprint_id'] ?? null,
            'blueprint_version' => $blueprintVersion?->version,
            'blueprint_version_id' => $governed ? $blueprintVersion->id : null,
            'bundle_checksum' => $governed ? $blueprintVersion->bundle_checksum : null,
            'request_params' => $requestFingerprint,
            'output_schema' => $blueprintVersion?->output_schema,
            'workflow_definition' => $workflowDefinition,
            'workflow_checksum' => $workflowChecksum,
            'effective_policy' => [
                'requires_approval' => $requiresApproval,
                'group_role' => $group->roleFor($request->user()),
                'user_role' => $request->user()->role?->name,
                'provider' => $group->cloudAccount->provider,
                'region' => $group->region,
            ],
            'approval_required' => $requiresApproval ? 'yes' : ($governed ? 'no' : 'auto-approved'),
            'requested_by' => $request->user()->id,
        ]);

        if (! $requiresApproval && ! $governed) {
            ProvisionVirtualMachine::dispatch($job->id);
        } elseif ($requiresApproval) {
            // Notify group owners that approval is required
            $owners = $group->members()->wherePivot('role', GroupRole::Owner->value)->get();
            if ($owners->isNotEmpty()) {
                $actionUrl = route('jobs.show', $job);
                $context = [
                    'job_id' => $job->id,
                    'vm_name' => $vm->name,
                    'vm_id' => $vm->id,
                    'action' => 'create',
                    'requester' => $request->user()->name,
                    'group' => $group->name,
                ];
                app(NotificationService::class)->dispatch(
                    'approval.required', $owners,
                    "Approval required: '{$vm->name}' build by {$request->user()->name}",
                    "{$request->user()->name} requested a new VM '{$vm->name}' in group '{$group->name}' and it requires owner approval.",
                    $context, $actionUrl
                );
            }
        }

        return redirect()->route('jobs.show', $job)->with('success', $requiresApproval
            ? 'VM request submitted for owner approval.'
            : ($governed ? 'VM request awaiting independent operator release.' : 'VM build queued.'));
    }

    /**
     * AJAX endpoint: return a cost estimate for a VM configuration.
     */
    private function usesControlledAwsImage(?array $workflow): bool
    {
        return collect($workflow['steps'] ?? [])->contains(function ($step): bool {
            $image = data_get($step, 'config.inputs.image');

            return data_get($step, 'type') === 'opentofu'
                && data_get($step, 'config.module_key') === 'aws/linux_vm'
                && data_get($step, 'config.module_version') === '1.0.0'
                && is_string($image)
                && preg_match('/^\{\{\s*(?:inputs|blueprint)\.image\s*\}\}$/', $image) === 1;
        });
    }

    public function costEstimate(VmGroup $group, Request $request, CostEstimateService $costService)
    {
        $this->authorize('create', [VirtualMachine::class, $group]);

        $data = $request->validate([
            'size' => ['required', 'string', 'max:100'],
            'os_disk_gb' => ['required', 'integer', 'min:1', 'max:32767'],
        ]);

        $estimate = $costService->estimate(
            $group->cloudAccount,
            $group->region,
            $data['size'],
            (int) $data['os_disk_gb']
        );

        return response()->json($estimate);
    }

    public function show(VirtualMachine $virtualMachine)
    {
        $virtualMachine->load([
            'group.members', 'owner', 'cloudAccount', 'cloudTarget', 'jobs.requester', 'schedules',
            'iacDeployment.resources', 'blueprint',
        ]);
        $this->authorize('view', $virtualMachine);

        $maintenanceActions = $virtualMachine->blueprint
            ? app(BlueprintMaintenanceService::class)->availableActions($virtualMachine)
            : [];

        return view('virtual-machines.show', compact('virtualMachine', 'maintenanceActions'));
    }

    public function webPreview(Request $request, VirtualMachine $virtualMachine, ?string $path = '')
    {
        $virtualMachine->loadMissing(['group.members', 'cloudAccount']);
        $this->authorize('view', $virtualMachine);

        abort_unless($virtualMachine->status === 'running', 409, 'The VM must be running before its web service can be previewed.');
        abort_unless(filled($virtualMachine->private_ip), 409, 'The VM has no private IP address to preview.');
        abort_if(str_contains((string) $path, '..'), 400, 'Invalid preview path.');

        $target = 'http://'.$virtualMachine->private_ip.'/'.ltrim((string) $path, '/');
        try {
            $response = Http::timeout(20)
                ->connectTimeout(5)
                ->withHeaders([
                    'Accept' => $request->header('Accept', '*/*'),
                    'User-Agent' => 'IntelliconOps-Web-Preview/1.0',
                ])
                ->get($target, $request->query());
        } catch (ConnectionException $exception) {
            abort(502, 'IntelliconOps could not reach the VM web service: '.$exception->getMessage());
        }

        $body = $response->body();
        $contentType = $response->header('Content-Type', 'application/octet-stream');
        if (str_contains(strtolower($contentType), 'text/html')) {
            $previewBase = route('virtual-machines.web-preview', ['virtualMachine' => $virtualMachine]).'/';
            $body = preg_replace('/(<(?:a|link)\b[^>]*\bhref=["\'])\/(?!\/)/i', '$1'.$previewBase, $body) ?? $body;
            $body = preg_replace('/(<(?:img|script|source)\b[^>]*\bsrc=["\'])\/(?!\/)/i', '$1'.$previewBase, $body) ?? $body;
            $baseTag = '<base href="'.e($previewBase).'">';
            $body = preg_replace('/<head\b[^>]*>/i', '$0'.$baseTag, $body, 1, $count) ?? $body;
            if (($count ?? 0) === 0) {
                $body = $baseTag.$body;
            }
        }

        return response($body, $response->status())
            ->header('Content-Type', $contentType)
            ->header('Cache-Control', 'no-store')
            ->header('Content-Security-Policy', "sandbox allow-forms allow-scripts; default-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:")
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function detectDrift(VirtualMachine $virtualMachine, DriftService $driftService)
    {
        $this->authorize('view', $virtualMachine);

        $result = $driftService->detectForVm($virtualMachine);

        if ($result['drift_status'] === 'drifted') {
            $count = count(array_filter($result['drifted_fields'] ?? [], fn ($f) => $f['drifted']));

            return back()->with('warning', "Drift detected: {$count} field(s) have diverged from the desired state.");
        }

        if ($result['drift_status'] === 'in_sync') {
            return back()->with('success', 'No drift detected — VM configuration matches the desired state.');
        }

        return back()->with('error', $result['error'] ?? 'Drift detection could not complete.');
    }

    public function extendLease(Request $request, VirtualMachine $virtualMachine)
    {
        $this->authorize('manage', $virtualMachine);

        if ($request->has('clear_lease')) {
            $virtualMachine->update(['lease_expires_at' => null, 'lease_notified_at' => null]);
            Audit::record('vm.lease_cleared', $virtualMachine);

            return back()->with('success', 'Lease cleared.');
        }

        $data = $request->validate([
            'lease_expires_at' => ['required', 'date', 'after:today'],
        ]);

        $virtualMachine->update([
            'lease_expires_at' => $data['lease_expires_at'],
            'lease_notified_at' => null, // reset so notifications fire for new date
        ]);
        Audit::record('vm.lease_updated', $virtualMachine, null, $data);

        return back()->with('success', 'Lease updated to '.$virtualMachine->lease_expires_at->format('d M Y').'.');
    }

    public function storeSchedule(Request $request, VirtualMachine $virtualMachine)
    {
        $this->authorize('manage', $virtualMachine);

        $data = $request->validate([
            'action' => ['required', 'in:start,stop'],
            'time' => ['required', 'date_format:H:i'],
            'days' => ['required', 'array', 'min:1'],
            'days.*' => ['integer', 'min:1', 'max:7'],
        ]);

        $virtualMachine->schedules()->create([
            'action' => $data['action'],
            'time' => $data['time'],
            'days' => $data['days'],
            'timezone' => 'UTC',
            'enabled' => true,
        ]);

        return back()->with('success', 'Schedule added.');
    }

    public function toggleSchedule(VirtualMachine $virtualMachine, VmSchedule $schedule)
    {
        $this->authorize('manage', $virtualMachine);
        abort_unless($schedule->virtual_machine_id === $virtualMachine->id, 404);

        $schedule->update(['enabled' => ! $schedule->enabled]);

        return back()->with('success', $schedule->enabled ? 'Schedule resumed.' : 'Schedule paused.');
    }

    public function destroySchedule(VirtualMachine $virtualMachine, VmSchedule $schedule)
    {
        $this->authorize('manage', $virtualMachine);
        abort_unless($schedule->virtual_machine_id === $virtualMachine->id, 404);

        $schedule->delete();

        return back()->with('success', 'Schedule deleted.');
    }

    public function refreshCost(VirtualMachine $virtualMachine, CostEstimateService $costService)
    {
        $this->authorize('manage', $virtualMachine);

        try {
            $estimate = $costService->estimate(
                $virtualMachine->cloudAccount,
                $virtualMachine->region,
                $virtualMachine->size,
                (int) $virtualMachine->os_disk_gb,
            );

            $virtualMachine->update([
                'monthly_cost_estimate' => $estimate['total_monthly'] > 0 ? $estimate['total_monthly'] : null,
                'cost_currency' => $estimate['currency'],
                'cost_breakdown' => $estimate['breakdown'],
            ]);

            return back()->with('success', 'Cost estimate refreshed.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Could not refresh cost estimate: '.$e->getMessage());
        }
    }

    public function destroy(VirtualMachine $virtualMachine)
    {
        $virtualMachine->load('group.members');
        $this->authorize('delete', $virtualMachine);
        abort_if($virtualMachine->status !== 'deleted', 409, 'Run the cloud delete action before removing this record.');
        Audit::record('vm.record_deleted', $virtualMachine, $virtualMachine->toArray());
        $virtualMachine->delete();

        return redirect()->route('virtual-machines.index')->with('success', 'VM record removed.');
    }
}
