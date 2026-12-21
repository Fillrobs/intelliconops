<?php

namespace App\Services;

use App\Models\CloudAccount;
use App\Models\VirtualMachine;
use App\Support\ProviderStatus;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class VirtualMachineInventorySynchronizer
{
    public function __construct(private CloudWorker $worker) {}

    /**
     * Reconcile one cloud account against a complete provider inventory.
     *
     * @return array{imported: int, updated: int, removed: int, skipped: int, discovered: int}
     */
    public function sync(CloudAccount $account, ?int $fallbackOwnerId = null): array
    {
        $result = $this->worker->discover($account);

        if (! ($result['ok'] ?? false)) {
            throw new RuntimeException((string) ($result['error'] ?? 'Discovery did not return a successful result.'));
        }

        $resources = collect($result['resources'] ?? [])
            ->filter(fn ($resource) => is_array($resource)
                && ($resource['resource_type'] ?? '') === 'virtual_machine'
                && filled($resource['external_id'] ?? null))
            ->values();

        return DB::transaction(function () use ($account, $fallbackOwnerId, $resources, $result): array {
            $group = $account->groups()->orderBy('id')->first();
            $ownerId = $group?->owner_user_id ?? $fallbackOwnerId;
            $seenExternalIds = [];
            $counts = [
                'imported' => 0,
                'updated' => 0,
                'removed' => 0,
                'skipped' => 0,
                'discovered' => $resources->count(),
            ];

            foreach ($resources as $resource) {
                $externalId = (string) $resource['external_id'];
                $seenExternalIds[] = $externalId;

                $vm = $account->virtualMachines()
                    ->where('external_id', $externalId)
                    ->first();

                if ($vm) {
                    $vm->update($this->attributesForExisting($account, $vm, $resource));
                    $counts['updated']++;

                    continue;
                }

                if (! $group || ! $ownerId) {
                    $counts['skipped']++;

                    continue;
                }

                VirtualMachine::create([
                    'vm_group_id' => $group->id,
                    'cloud_account_id' => $account->id,
                    'owner_user_id' => $ownerId,
                    'name' => $resource['name'] ?? $externalId,
                    'provider' => $account->provider,
                    'external_id' => $externalId,
                    'status' => isset($resource['status'])
                        ? ProviderStatus::normalize($account->provider, (string) $resource['status'])
                        : 'imported',
                    'origin' => 'imported',
                    'region' => $resource['region'] ?? $group->region,
                    'resource_group_name' => $resource['resource_group'] ?? $group->resource_group_name,
                    'size' => $resource['size'] ?? 'Unknown',
                    'image' => $resource['image'] ?? 'Unknown',
                    'os_disk_gb' => $resource['os_disk_gb'] ?? 32,
                    'private_ip' => $resource['private_ip'] ?? null,
                    'public_ip' => $resource['public_ip'] ?? null,
                    'last_discovered_at' => now(),
                    'last_synced_at' => now(),
                    'observed_state' => $this->observedState($resource),
                    'drift_status' => 'in_sync',
                ]);
                $counts['imported']++;
            }

            $missing = $account->virtualMachines()
                ->whereNotNull('external_id')
                ->whereNotIn('status', ['deleted', 'terminated', 'removed'])
                ->when(
                    $seenExternalIds !== [],
                    fn ($query) => $query->whereNotIn('external_id', $seenExternalIds)
                )
                ->get();

            foreach ($missing as $vm) {
                $vm->update([
                    'status' => 'removed',
                    'private_ip' => null,
                    'public_ip' => null,
                    'last_synced_at' => now(),
                    'observed_state' => array_replace($vm->observed_state ?? [], [
                        'status' => 'removed',
                        'removed_at' => now()->toIso8601String(),
                    ]),
                ]);
                $counts['removed']++;
            }

            $account->update([
                'last_discovered_at' => now(),
                'discovered_resource_count' => $result['total_discovered'] ?? $resources->count(),
            ]);

            return $counts;
        });
    }

    /** @return array<string, mixed> */
    private function attributesForExisting(CloudAccount $account, VirtualMachine $vm, array $resource): array
    {
        $attributes = [
            'name' => $resource['name'] ?? $vm->name,
            'status' => isset($resource['status'])
                ? ProviderStatus::normalize($account->provider, (string) $resource['status'])
                : $vm->status,
            'region' => $resource['region'] ?? $vm->region,
            'resource_group_name' => $resource['resource_group'] ?? $vm->resource_group_name,
            'size' => $resource['size'] ?? $vm->size,
            'image' => $resource['image'] ?? $vm->image,
            'os_disk_gb' => $resource['os_disk_gb'] ?? $vm->os_disk_gb,
            'last_discovered_at' => now(),
            'last_synced_at' => now(),
            'observed_state' => $this->observedState($resource),
        ];

        foreach (['private_ip', 'public_ip'] as $key) {
            if (array_key_exists($key, $resource)) {
                $attributes[$key] = $resource[$key];
            }
        }

        if ($vm->origin !== 'managed') {
            $attributes['drift_status'] = 'in_sync';
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    private function observedState(array $resource): array
    {
        return [
            'name' => $resource['name'] ?? null,
            'region' => $resource['region'] ?? null,
            'size' => $resource['size'] ?? null,
            'image' => $resource['image'] ?? null,
            'os_disk_gb' => $resource['os_disk_gb'] ?? null,
            'private_ip' => $resource['private_ip'] ?? null,
            'public_ip' => $resource['public_ip'] ?? null,
            'status' => $resource['status'] ?? null,
        ];
    }
}
