<?php

namespace App\Http\Controllers;

use App\Models\CloudTarget;
use App\Models\CloudTargetHealthCheck;
use App\Models\ProviderType;
use App\Models\VirtualMachine;
use App\Services\HyperVClient;
use App\Support\Audit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;

class CloudTargetController extends Controller
{
    public function index()
    {
        $targets = CloudTarget::with(['providerType', 'latestHealthCheck'])
            ->orderBy('name')
            ->get();

        $providerTypes = ProviderType::orderBy('sort_order')->get()->groupBy('category');

        return view('cloud-targets.index', [
            'targets' => $targets,
            'providerTypes' => $providerTypes,
        ]);
    }

    public function create(Request $request)
    {
        $providerTypes = ProviderType::orderBy('sort_order')->get();

        $selectedType = $request->query('provider_type')
            ? ProviderType::where('key', $request->query('provider_type'))->first()
            : null;

        return view('cloud-targets.create', [
            'target' => null,
            'providerTypes' => $providerTypes,
            'selectedType' => $selectedType,
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->hasPermission('*'), 403);

        $data = $this->validated($request);

        $target = CloudTarget::create([
            ...$data,
            'status' => 'unconfigured',
            'created_by' => $request->user()->id,
        ]);

        Audit::record('cloud_target.created', $target, null, $target->toArray());

        return redirect()
            ->route('cloud-targets.show', $target)
            ->with('success', "Cloud target '{$target->name}' created. Test the connection when ready.");
    }

    public function show(CloudTarget $cloudTarget)
    {
        $cloudTarget->load(['providerType', 'creator']);

        $healthHistory = CloudTargetHealthCheck::where('cloud_target_id', $cloudTarget->id)
            ->orderByDesc('checked_at')
            ->limit(10)
            ->get();

        $resources = VirtualMachine::where('cloud_target_id', $cloudTarget->id)
            ->where('origin', 'discovered')
            ->where('status', '!=', 'deleted')
            ->orderBy('name')
            ->get();

        return view('cloud-targets.show', [
            'target' => $cloudTarget,
            'healthHistory' => $healthHistory,
            'resources' => $resources,
        ]);
    }

    public function edit(CloudTarget $cloudTarget)
    {
        abort_unless(request()->user()->hasPermission('*'), 403);

        $providerTypes = ProviderType::orderBy('sort_order')->get();

        return view('cloud-targets.create', [
            'target' => $cloudTarget->load('providerType'),
            'providerTypes' => $providerTypes,
            'selectedType' => $cloudTarget->providerType,
        ]);
    }

    public function update(Request $request, CloudTarget $cloudTarget)
    {
        abort_unless($request->user()->hasPermission('*'), 403);

        $before = $cloudTarget->toArray();
        $data = $this->validated($request, $cloudTarget);

        // Preserve the stored bearer token if the edit form left the field blank
        if (empty($data['configuration']['bearer_token'] ?? null)
            && ! empty($cloudTarget->configuration['bearer_token'] ?? null)) {
            $data['configuration']['bearer_token'] = $cloudTarget->configuration['bearer_token'];
        }

        $cloudTarget->update($data);

        Audit::record('cloud_target.updated', $cloudTarget, $before, $cloudTarget->fresh()->toArray());

        return redirect()
            ->route('cloud-targets.show', $cloudTarget)
            ->with('success', 'Cloud target updated.');
    }

    public function destroy(Request $request, CloudTarget $cloudTarget)
    {
        abort_unless($request->user()->hasPermission('*'), 403);

        $before = $cloudTarget->toArray();
        $cloudTarget->delete();

        Audit::record('cloud_target.deleted', null, $before);

        return redirect()
            ->route('cloud-targets.index')
            ->with('success', "Cloud target '{$cloudTarget->name}' deleted.");
    }

    public function sync(Request $request, CloudTarget $cloudTarget)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $this->abortUnlessHyperV($cloudTarget);

        try {
            $summary = $this->performSync($cloudTarget);
        } catch (\Throwable $e) {
            return redirect()->route('cloud-targets.show', $cloudTarget)
                ->with('error', "Sync failed: {$e->getMessage()}");
        }

        return redirect()->route('cloud-targets.show', $cloudTarget)
            ->with('success', "Sync complete — {$summary['total']} VMs found ({$summary['added']} added, {$summary['updated']} updated, {$summary['missing']} missing).");
    }

    // ─── VM lifecycle ─────────────────────────────────────────────────────────

    public function vmForm(Request $request, CloudTarget $cloudTarget)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $this->abortUnlessHyperV($cloudTarget);

        try {
            $client = new HyperVClient($cloudTarget);
            $switches = $client->listSwitches();
            $images = $client->listImages();
        } catch (\Throwable $e) {
            return redirect()->route('cloud-targets.show', $cloudTarget)
                ->with('error', "Could not load provider data: {$e->getMessage()}");
        }

        return view('cloud-targets.vms.create', [
            'target' => $cloudTarget,
            'switches' => $switches,
            'images' => $images,
        ]);
    }

    public function createVm(Request $request, CloudTarget $cloudTarget)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $this->abortUnlessHyperV($cloudTarget);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9_\-. ]{0,62}$/'],
            'generation' => ['required', 'integer', 'in:1,2'],
            'cpu_count' => ['required', 'integer', 'min:1', 'max:64'],
            'memory_mb' => ['required', 'integer', 'min:256', 'max:1048576'],
            'disk_size_gb' => ['required', 'integer', 'min:5', 'max:65536'],
            'switch_name' => ['required', 'string', 'max:100'],
            'iso_id' => ['nullable', 'string', 'max:100'],
            'start_after_create' => ['nullable', 'boolean'],
        ]);

        try {
            (new HyperVClient($cloudTarget))->createVm([
                'name' => $data['name'],
                'generation' => (int) $data['generation'],
                'cpu_count' => (int) $data['cpu_count'],
                'memory_mb' => (int) $data['memory_mb'],
                'disk_size_gb' => (int) $data['disk_size_gb'],
                'switch_name' => $data['switch_name'],
                'iso_id' => $data['iso_id'] ?? null,
                'start_after_create' => (bool) ($data['start_after_create'] ?? false),
            ]);
        } catch (\Throwable $e) {
            return redirect()->route('cloud-targets.show', $cloudTarget)
                ->with('error', "VM creation failed: {$e->getMessage()}");
        }

        Audit::record('cloud_target.vm_created', $cloudTarget, null, ['name' => $data['name']]);

        try {
            $this->performSync($cloudTarget);
        } catch (\Throwable) {
            // creation succeeded; a later sync reconciles inventory
        }

        return redirect()->route('cloud-targets.show', $cloudTarget)
            ->with('success', "VM '{$data['name']}' created on {$cloudTarget->name}.");
    }

    public function vmAction(Request $request, CloudTarget $cloudTarget, string $resourceId, string $action)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $this->abortUnlessHyperV($cloudTarget);
        abort_unless(in_array($action, ['start', 'stop', 'restart'], true), 404);

        try {
            $client = new HyperVClient($cloudTarget);
            match ($action) {
                'start' => $client->startVm($resourceId),
                'stop' => $client->stopVm($resourceId),
                'restart' => $client->restartVm($resourceId),
            };
        } catch (\Throwable $e) {
            return redirect()->route('cloud-targets.show', $cloudTarget)
                ->with('error', "VM {$action} failed: {$e->getMessage()}");
        }

        Audit::record("cloud_target.vm_{$action}", $cloudTarget, null, ['provider_resource_id' => $resourceId]);

        try {
            $this->performSync($cloudTarget);
        } catch (\Throwable) {
        }

        return redirect()->route('cloud-targets.show', $cloudTarget)
            ->with('success', "VM {$action} requested.");
    }

    public function deleteVm(Request $request, CloudTarget $cloudTarget, string $resourceId)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $this->abortUnlessHyperV($cloudTarget);

        $removeDisks = (bool) ($request->input('remove_disks') ?? false);

        try {
            (new HyperVClient($cloudTarget))->deleteVm($resourceId, $removeDisks);
        } catch (\Throwable $e) {
            return redirect()->route('cloud-targets.show', $cloudTarget)
                ->with('error', "VM delete failed: {$e->getMessage()}");
        }

        Audit::record('cloud_target.vm_deleted', $cloudTarget, null, ['provider_resource_id' => $resourceId]);

        try {
            $this->performSync($cloudTarget);
        } catch (\Throwable) {
        }

        return redirect()->route('cloud-targets.show', $cloudTarget)
            ->with('success', 'VM deleted.');
    }

    // ─── Internal helpers ──────────────────────────────────────────────────────

    private function abortUnlessHyperV(CloudTarget $cloudTarget): void
    {
        abort_unless($cloudTarget->providerType->driver === 'hyperv', 422, 'This action is only available for Hyper-V targets.');
    }

    /** @return array{total:int, added:int, updated:int, missing:int} */
    private function performSync(CloudTarget $cloudTarget): array
    {
        $vms = (new HyperVClient($cloudTarget))->listVms();

        $now = now();
        $seenExternalIds = [];
        $added = $updated = 0;

        foreach ($vms as $vm) {
            $externalId = $vm['provider_id'] ?? null;
            if (! $externalId) {
                continue;
            }
            $seenExternalIds[] = $externalId;

            $existing = VirtualMachine::where('cloud_target_id', $cloudTarget->id)
                ->where('external_id', $externalId)
                ->first();

            $attributes = [
                'cloud_target_id' => $cloudTarget->id,
                'vm_group_id' => null,
                'cloud_account_id' => null,
                'owner_user_id' => $existing?->owner_user_id ?? $cloudTarget->created_by,
                'name' => $vm['name'] ?? $externalId,
                'provider' => 'hyperv',
                'external_id' => $externalId,
                'status' => $this->mapHyperVState($vm['state'] ?? 'Off'),
                'origin' => 'discovered',
                'region' => $cloudTarget->region ?? 'local',
                'resource_group_name' => $cloudTarget->name,
                'size' => $this->summarizeSize($vm),
                'image' => null,
                'observed_state' => $vm,
                'private_ip' => $this->normalizeIp($vm['primary_ip'] ?? null),
                'last_synced_at' => $now,
                'last_discovered_at' => $now,
            ];

            if ($existing) {
                $existing->update($attributes);
                $updated++;
            } else {
                VirtualMachine::create($attributes);
                $added++;
            }
        }

        // Mark VMs of this target no longer reported by the agent as deleted.
        $missing = VirtualMachine::where('cloud_target_id', $cloudTarget->id)
            ->where('origin', 'discovered')
            ->whereNotIn('external_id', $seenExternalIds)
            ->count();

        VirtualMachine::where('cloud_target_id', $cloudTarget->id)
            ->where('origin', 'discovered')
            ->whereNotIn('external_id', $seenExternalIds)
            ->update(['status' => 'deleted', 'updated_at' => $now]);

        $total = count($seenExternalIds);
        $cloudTarget->update(['resource_count' => $total, 'last_sync_at' => $now]);

        Audit::record('cloud_target.inventory_synced', $cloudTarget, null, [
            'total' => $total, 'added' => $added, 'updated' => $updated, 'missing' => $missing,
        ]);

        return ['total' => $total, 'added' => $added, 'updated' => $updated, 'missing' => $missing];
    }

    private function mapHyperVState(string $state): string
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

    private function summarizeSize(array $vm): string
    {
        $cpu = $vm['cpu_count'] ?? null;
        $memBytes = $vm['memory_assigned_bytes'] ?? null;

        if ($cpu === null && $memBytes === null) {
            return '—';
        }

        $parts = [];
        if ($cpu !== null) {
            $parts[] = "{$cpu} vCPU";
        }
        if ($memBytes !== null) {
            $parts[] = round($memBytes / 1073741824, 1).' GB';
        }

        return implode(' / ', $parts);
    }

    private function normalizeIp(?string $ip): ?string
    {
        if (! $ip) {
            return null;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : null;
    }

    public function test(Request $request, CloudTarget $cloudTarget)
    {
        abort_unless($request->user()->hasPermission('*'), 403);

        $start = microtime(true);
        $result = $this->runConnectionTest($cloudTarget);
        $latencyMs = (int) round((microtime(true) - $start) * 1000);

        $status = $result['ok'] ? 'connected' : 'failed';
        $cloudTarget->update(['status' => $status, 'last_checked_at' => now()]);

        CloudTargetHealthCheck::create([
            'cloud_target_id' => $cloudTarget->id,
            'status' => $result['ok'] ? 'ok' : 'failed',
            'message' => $result['message'],
            'latency_ms' => $latencyMs,
            'details' => $result['details'] ?? null,
            'checked_at' => now(),
        ]);

        Audit::record('cloud_target.connection_tested', $cloudTarget, null, [
            'status' => $status,
            'latency_ms' => $latencyMs,
            'message' => $result['message'],
        ]);

        if ($request->wantsJson()) {
            return response()->json([...$result, 'latency_ms' => $latencyMs, 'status' => $status]);
        }

        return redirect()
            ->route('cloud-targets.show', $cloudTarget)
            ->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    private function runConnectionTest(CloudTarget $cloudTarget): array
    {
        $driver = $cloudTarget->providerType->driver ?? 'unknown';

        // Hyper-V: HTTP GET to the agent /health endpoint
        if ($driver === 'hyperv') {
            return $this->testHyperVAgent($cloudTarget);
        }

        // Other providers: placeholder — real adapters wired in Phase 3+
        return [
            'ok' => false,
            'message' => "Connection testing for {$cloudTarget->providerType->name} targets is not yet implemented.",
            'details' => [],
        ];
    }

    private function testHyperVAgent(CloudTarget $cloudTarget): array
    {
        $endpoint = rtrim($cloudTarget->endpoint ?? '', '/');

        if (blank($endpoint)) {
            return ['ok' => false, 'message' => 'No agent URL configured.', 'details' => []];
        }

        try {
            $body = (new HyperVClient($cloudTarget))->health();
            $hypervAvailable = (bool) ($body['hyperv_available'] ?? false);

            if (! $hypervAvailable) {
                return [
                    'ok' => false,
                    'message' => 'Agent is reachable but reports Hyper-V is not available on host '.($body['hostname'] ?? 'unknown').'.',
                    'details' => $body,
                ];
            }

            return [
                'ok' => true,
                'message' => 'Connected. Agent v'.($body['version'] ?? '?').' on '.($body['hostname'] ?? 'unknown').' — Hyper-V available.',
                'details' => $body,
            ];
        } catch (ConnectionException $e) {
            return [
                'ok' => false,
                'message' => "Could not reach agent at {$endpoint}: {$e->getMessage()}",
                'details' => ['error' => $e->getMessage()],
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => "Connection test failed: {$e->getMessage()}",
                'details' => ['error' => $e->getMessage()],
            ];
        }
    }

    private function validated(Request $request, ?CloudTarget $existing = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider_type_id' => ['required', 'exists:provider_types,id'],
            'description' => ['nullable', 'string', 'max:500'],
            'endpoint' => ['nullable', 'string', 'max:500', 'url'],
            'region' => ['nullable', 'string', 'max:100'],
            'environment' => ['nullable', 'string', 'max:32', 'in:production,staging,development,lab,test'],
            'connection_method' => ['nullable', 'string', 'max:32'],
            'credential_reference' => ['nullable', 'string', 'max:255'],
            'enabled' => ['nullable', 'boolean'],
            'configuration' => ['nullable', 'array'],
            'configuration.verify_tls' => ['nullable', 'boolean'],
            // bearer_token accepted only on create/edit — never logged
            'configuration.bearer_token' => ['nullable', 'string', 'max:500'],
        ]);

        $data['enabled'] = $request->boolean('enabled', true);

        return $data;
    }
}
