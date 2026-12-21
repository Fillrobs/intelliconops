<?php

namespace App\Services;

use App\Models\CloudAccount;
use App\Models\VirtualMachine;

class DriftService
{
    public function __construct(private CloudWorker $worker) {}

    /**
     * Detect drift for a single VM and update its drift status and observed state.
     */
    public function detectForVm(VirtualMachine $vm): array
    {
        $vm->loadMissing('cloudAccount');
        $account = $vm->cloudAccount;

        if (! $account || ! $vm->external_id) {
            $vm->update([
                'drift_status' => 'unknown',
                'observed_state' => null,
            ]);

            return [
                'drift_status' => 'unknown',
                'error' => 'VM is not fully provisioned (missing cloud account or external ID).',
            ];
        }

        // resource_group_name is only required for Azure
        if ($account->provider === 'azure' && ! $vm->resource_group_name) {
            $vm->update([
                'drift_status' => 'unknown',
                'observed_state' => null,
            ]);

            return [
                'drift_status' => 'unknown',
                'error' => 'VM is not fully provisioned (missing resource group).',
            ];
        }

        $desired = $this->buildDesiredState($vm);

        try {
            $result = $this->worker->detectDrift($account, [
                'external_id' => $vm->external_id,
                'resource_group_name' => $vm->resource_group_name,
                'name' => $vm->name,
            ], $desired);
        } catch (\Throwable $e) {
            report($e);
            $vm->update(['drift_status' => 'unknown']);

            return [
                'drift_status' => 'unknown',
                'error' => $e->getMessage(),
            ];
        }

        $driftStatus = $result['drift_status'] ?? 'unknown';
        $observedState = $result['observed_state'] ?? null;
        $driftedFields = $result['drifted_fields'] ?? [];
        $error = $result['error'] ?? null;

        $vm->update([
            'drift_status' => $driftStatus,
            'observed_state' => $observedState,
            'last_applied_state' => $driftStatus === 'in_sync' ? $observedState : $vm->last_applied_state,
            'last_synced_at' => now(),
        ]);

        // Sync live state from the cloud provider into the VM record so the
        // page immediately reflects the actual instance status, IPs, and size.
        if ($observedState && $driftStatus !== 'unknown') {
            $syncFields = [];
            if (isset($observedState['status'])) {
                $syncFields['status'] = $observedState['status'];
            }
            if (isset($observedState['private_ip'])) {
                $syncFields['private_ip'] = $observedState['private_ip'];
            }
            if (isset($observedState['public_ip'])) {
                $syncFields['public_ip'] = $observedState['public_ip'];
            }
            if (isset($observedState['size'])) {
                $syncFields['size'] = $observedState['size'];
            }
            if ($syncFields) {
                $vm->update($syncFields);
            }
        }

        return [
            'drift_status' => $driftStatus,
            'observed_state' => $observedState,
            'drifted_fields' => $driftedFields,
            'error' => $error,
        ];
    }

    /**
     * Detect drift for all managed VMs across all enabled Azure accounts.
     */
    public function detectAll(): array
    {
        $accounts = CloudAccount::where('provider', 'azure')
            ->where('enabled', true)
            ->get();

        $totalChecked = 0;
        $inSync = 0;
        $drifted = 0;
        $unknown = 0;
        $errors = [];

        foreach ($accounts as $account) {
            $vms = VirtualMachine::where('cloud_account_id', $account->id)
                ->where('origin', 'managed')
                ->whereNotNull('external_id')
                ->get();

            foreach ($vms as $vm) {
                $totalChecked++;
                $result = $this->detectForVm($vm);

                match ($result['drift_status']) {
                    'in_sync' => $inSync++,
                    'drifted' => $drifted++,
                    default => $unknown++,
                };

                if (! empty($result['error'])) {
                    $errors[] = "{$vm->name}: {$result['error']}";
                }
            }
        }

        return compact('totalChecked', 'inSync', 'drifted', 'unknown', 'errors');
    }

    /**
     * Build the desired state payload for drift comparison from the VM record.
     */
    private function buildDesiredState(VirtualMachine $vm): array
    {
        $desired = [
            'name' => $vm->name,
            'region' => $vm->region,
            'size' => $vm->size,
            'image' => $vm->image,
            'os_disk_gb' => $vm->os_disk_gb,
            'private_ip' => $vm->private_ip,
            'public_ip' => $vm->public_ip,
        ];

        // Use explicitly stored desired_state if available (for imported VMs
        // this will be null, meaning no desired state exists to compare against).
        if ($vm->desired_state && ! empty($vm->desired_state)) {
            $desired = array_merge($desired, $vm->desired_state);
        }

        return $desired;
    }
}
