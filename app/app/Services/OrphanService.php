<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\CloudAccount;
use App\Models\OrphanedResource;
use App\Models\ProvisioningJob;
use App\Support\Audit;

class OrphanService
{
    public function __construct(private CloudWorker $worker) {}

    /**
     * Detect orphaned resources across all enabled Azure accounts.
     * Upserts findings into the orphaned_resources table.
     */
    public function detectAll(): array
    {
        $accounts = CloudAccount::where('provider', 'azure')
            ->where('enabled', true)
            ->get();

        $totalOrphaned = 0;
        $rgsScanned = 0;
        $byType = ['managed_disk' => 0, 'network_interface' => 0, 'public_ip_address' => 0];
        $errors = [];

        foreach ($accounts as $account) {
            try {
                $result = $this->worker->detectOrphans($account);
            } catch (\Throwable $e) {
                report($e);
                $errors[] = "{$account->name}: {$e->getMessage()}";

                continue;
            }

            $resources = $result['resources'] ?? [];
            $rgsScanned += $result['resource_groups_scanned'] ?? 0;

            // Mark all previously discovered orphans for this account that
            // were NOT seen in this scan as cleaned (they no longer exist).
            $seenIds = collect($resources)->pluck('resource_id')->filter()->toArray();

            OrphanedResource::where('cloud_account_id', $account->id)
                ->whereNull('cleaned_up_at')
                ->whereNotIn('resource_id', $seenIds)
                ->update(['cleaned_up_at' => now()]);

            foreach ($resources as $resource) {
                $orphan = OrphanedResource::updateOrCreate(
                    [
                        'cloud_account_id' => $account->id,
                        'resource_id' => $resource['resource_id'],
                    ],
                    [
                        'provider' => $account->provider,
                        'resource_type' => $resource['resource_type'],
                        'name' => $resource['name'],
                        'resource_group' => $resource['resource_group'],
                        'region' => $resource['region'] ?? null,
                        'status' => $resource['status'] ?? null,
                        'size_gb' => $resource['size_gb'] ?? null,
                        'sku' => $resource['sku'] ?? null,
                        'ip_address' => $resource['ip_address'] ?? null,
                        'created_in_provider_at' => $resource['created_in_provider_at'] ?? null,
                        'monthly_cost_estimate' => $resource['monthly_cost_estimate'] ?? null,
                        'discovered_at' => now(),
                        'cleaned_up_at' => null, // re-discovered, so not cleaned
                        'raw' => $resource['raw'] ?? null,
                    ]
                );

                if ($orphan->wasRecentlyCreated || $orphan->cleaned_up_at === null) {
                    $totalOrphaned++;
                    $byType[$resource['resource_type']] = ($byType[$resource['resource_type']] ?? 0) + 1;
                }
            }
        }

        return compact('totalOrphaned', 'rgsScanned', 'byType', 'errors');
    }

    /**
     * Clean up a single orphaned resource with a safety double-check.
     */
    public function cleanup(OrphanedResource $orphan, int $userId): array
    {
        if ($orphan->is_cleaned) {
            return ['ok' => false, 'error' => 'This resource has already been cleaned up.'];
        }

        $orphan->loadMissing('cloudAccount');

        // Create a provisioning job for the audit trail
        $job = ProvisioningJob::create([
            'virtual_machine_id' => null,
            'requested_by' => $userId,
            'approved_by' => $userId,
            'approved_at' => now(),
            'action' => 'cleanup_orphan',
            'status' => JobStatus::Queued,
            'request' => [
                'orphaned_resource_id' => $orphan->id,
                'resource_type' => $orphan->resource_type,
                'name' => $orphan->name,
                'resource_id' => $orphan->resource_id,
                'resource_group' => $orphan->resource_group,
            ],
        ]);

        Audit::record('orphan.cleanup.requested', $orphan, null, $orphan->toArray());

        $job->update(['status' => JobStatus::Running, 'started_at' => now()]);

        try {
            $result = $this->worker->cleanupOrphan($orphan->cloudAccount, [
                'resource_type' => $orphan->resource_type,
                'resource_id' => $orphan->resource_id,
                'resource_group' => $orphan->resource_group,
                'name' => $orphan->name,
            ]);
        } catch (\Throwable $e) {
            report($e);
            $job->update([
                'status' => JobStatus::Failed,
                'error' => $e->getMessage(),
                'finished_at' => now(),
            ]);
            Audit::record('orphan.cleanup.failed', $orphan, null, ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => $e->getMessage()];
        }

        if ($result['deleted'] ?? false) {
            $orphan->update([
                'cleaned_up_at' => now(),
                'cleanup_job_id' => $job->id,
            ]);
            $job->update([
                'status' => JobStatus::Succeeded,
                'result' => $result,
                'finished_at' => now(),
            ]);
            Audit::record('orphan.cleanup.succeeded', $orphan);

            return ['ok' => true];
        }

        $job->update([
            'status' => JobStatus::Failed,
            'error' => $result['error'] ?? 'Cleanup was not successful.',
            'finished_at' => now(),
        ]);

        return ['ok' => false, 'error' => $result['error'] ?? 'Cleanup was not successful.'];
    }

    /**
     * Get the total estimated monthly cost of all uncleaned orphaned resources.
     */
    public function totalMonthlyWaste(): float
    {
        return (float) OrphanedResource::uncleaned()
            ->sum('monthly_cost_estimate');
    }
}
