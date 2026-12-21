<?php

namespace App\Console\Commands;

use App\Models\CloudAccount;
use App\Models\VirtualMachine;
use App\Services\CloudWorker;
use App\Support\ProviderStatus;
use Illuminate\Console\Command;

class DiscoverAzureResources extends Command
{
    protected $signature = 'intelliconops:discover-azure
                            {account? : Cloud account ID or name}
                            {--all : Discover all enabled Azure cloud accounts}
                            {--import : Import discovered resources into local inventory}';

    protected $description = 'Discover existing resources across enabled cloud accounts and optionally import them into the IntelliconOps inventory.';

    public function handle(CloudWorker $worker): int
    {
        $query = CloudAccount::whereIn('provider', ['azure', 'aws', 'gcp'])->where('enabled', true);

        if (! $this->option('all') && $this->argument('account')) {
            $account = is_numeric($this->argument('account'))
                ? $query->find($this->argument('account'))
                : $query->where('name', $this->argument('account'))->first();

            if (! $account) {
                $this->error('Cloud account not found.');

                return self::FAILURE;
            }

            return $this->discoverAccount($worker, $account);
        }

        if ($this->option('all')) {
            $accounts = $query->get();
            if ($accounts->isEmpty()) {
                $this->warn('No enabled cloud accounts found.');

                return self::SUCCESS;
            }

            $totalDiscovered = 0;
            foreach ($accounts as $account) {
                $result = $this->discoverAccount($worker, $account);
                if ($result === self::SUCCESS) {
                    $totalDiscovered += $account->discovered_resource_count;
                }
            }
            $this->info("Total discovered across {$accounts->count()} accounts: {$totalDiscovered} resources.");

            return self::SUCCESS;
        }

        $accounts = $query->get();
        if ($accounts->isEmpty()) {
            $this->warn('No enabled cloud accounts found.');

            return self::SUCCESS;
        }

        $this->info('Available cloud accounts:');
        foreach ($accounts as $acc) {
            $this->line("  [{$acc->id}] {$acc->name} ({$acc->subscription_id})");
        }
        $this->line('');
        $this->info('Run with --all to discover all, or specify an account ID/name.');

        return self::SUCCESS;
    }

    private function discoverAccount(CloudWorker $worker, CloudAccount $account): int
    {
        $this->info("Discovering resources for {$account->name}...");

        try {
            $result = $worker->discover($account);
        } catch (\Throwable $e) {
            $this->error("Discovery failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $resourceCount = $result['total_discovered'] ?? 0;
        $rgsScanned = $result['resource_groups_scanned'] ?? 0;
        $this->info("Scanned {$rgsScanned} resource groups, found {$resourceCount} resources.");

        $account->update([
            'last_discovered_at' => now(),
            'discovered_resource_count' => $resourceCount,
        ]);

        if ($this->option('import') && ($result['ok'] ?? false)) {
            return $this->importResources($account, $result['resources'] ?? []);
        }

        return self::SUCCESS;
    }

    private function importResources(CloudAccount $account, array $resources): int
    {
        $imported = 0;
        $updated = 0;
        $defaultGroup = $account->groups()->first();
        $ownerId = $defaultGroup?->owner_user_id ?? 1;

        $this->withProgressBar($resources, function (array $resource) use ($account, $defaultGroup, $ownerId, &$imported, &$updated) {
            if (($resource['resource_type'] ?? '') !== 'virtual_machine') {
                return;
            }

            $existing = VirtualMachine::where('external_id', $resource['external_id'])->first();

            if ($existing) {
                $updates = [
                    'status' => ProviderStatus::normalize($account->provider, $resource['status'] ?? $existing->status),
                    'size' => $resource['size'] ?? $existing->size,
                    'image' => $resource['image'] ?? $existing->image,
                    'os_disk_gb' => $resource['os_disk_gb'] ?? $existing->os_disk_gb,
                    'private_ip' => $resource['private_ip'] ?? $existing->private_ip,
                    'public_ip' => $resource['public_ip'] ?? $existing->public_ip,
                    'last_discovered_at' => now(),
                    'last_synced_at' => now(),
                    'observed_state' => $this->buildObservedState($resource),
                ];
                if ($existing->origin !== 'managed') {
                    $updates['drift_status'] = 'in_sync';
                }
                $existing->update($updates);
                $updated++;
            } else {
                VirtualMachine::create([
                    'vm_group_id' => $defaultGroup?->id,
                    'cloud_account_id' => $account->id,
                    'owner_user_id' => $ownerId,
                    'name' => $resource['name'],
                    'provider' => $account->provider,
                    'external_id' => $resource['external_id'],
                    'status' => isset($resource['status'])
                        ? ProviderStatus::normalize($account->provider, $resource['status'])
                        : 'imported',
                    'origin' => 'imported',
                    'region' => $resource['region'] ?? $account->groups()->first()?->region ?? 'uksouth',
                    'resource_group_name' => $resource['resource_group'],
                    'size' => $resource['size'] ?? 'Unknown',
                    'image' => $resource['image'] ?? 'Unknown',
                    'os_disk_gb' => $resource['os_disk_gb'] ?? 32,
                    'private_ip' => $resource['private_ip'],
                    'public_ip' => $resource['public_ip'],
                    'last_discovered_at' => now(),
                    'last_synced_at' => now(),
                    'observed_state' => $this->buildObservedState($resource),
                    'drift_status' => 'in_sync',
                ]);
                $imported++;
            }
        });

        $this->newLine();
        $this->info("Import complete: {$imported} new resources imported, {$updated} existing resources updated.");

        return self::SUCCESS;
    }

    private function buildObservedState(array $resource): array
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
