<?php

namespace App\Services;

use App\Models\CloudAccount;
use RuntimeException;

class IacBlueprintBindingContext
{
    /** @return array<string, mixed> */
    public function for(CloudAccount $account, array $requestInputs): array
    {
        if ($account->provider === 'aws') {
            return $this->aws($account);
        }
        if ($account->provider !== 'gcp') {
            return [];
        }

        $projectId = strtolower(trim((string) data_get($account->settings, 'gcp_project_id')));
        $serviceAccountEmail = strtolower(trim((string) data_get($account->settings, 'gcp_service_account_email')));
        $diskEncryptionKey = trim((string) data_get($account->settings, 'gcp_disk_encryption_key'));
        $region = strtolower(trim((string) ($requestInputs['region'] ?? '')));

        if ($projectId === '' || $serviceAccountEmail === '' || $diskEncryptionKey === '' || $region === '') {
            throw new RuntimeException('The selected GCP connection must define a project, service account, customer-managed disk key and request region before its OpenTofu Blueprint can run.');
        }
        if (preg_match('/^projects\/[a-z][a-z0-9-]{4,28}[a-z0-9]\/locations\/[a-z0-9-]+\/keyRings\/[A-Za-z0-9_-]{1,63}\/cryptoKeys\/[A-Za-z0-9_-]{1,63}$/', $diskEncryptionKey) !== 1) {
            throw new RuntimeException('The selected GCP connection has an invalid customer-managed disk encryption key.');
        }

        return [
            'cloud_account' => [
                'project_id' => $projectId,
                'service_account_email' => $serviceAccountEmail,
                'zone' => $region.'-a',
                'disk_encryption_key' => $diskEncryptionKey,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function aws(CloudAccount $account): array
    {
        $securityGroupId = strtolower(trim((string) data_get($account->settings, 'aws_workload_security_group_id')));
        $keyName = trim((string) data_get($account->connectivity_config, 'key_name'));
        if (preg_match('/^sg-[a-f0-9]{8,17}$/', $securityGroupId) !== 1 || $keyName === '') {
            throw new RuntimeException('The selected AWS connection must define a dedicated workload security-group ID and EC2 key-pair name before its OpenTofu Blueprint can run.');
        }
        $knownRouterSecurityGroups = collect([
            data_get($account->connectivity_config, 'router_security_group_id'),
            data_get($account->connectivity_state, 'router_security_group_id'),
            data_get($account->connectivity_state, 'security_group_id'),
        ])->filter()->map(fn (mixed $value): string => strtolower(trim((string) $value)));
        if ($knownRouterSecurityGroups->contains($securityGroupId)) {
            throw new RuntimeException('The AWS workload security group must be separate from the WireGuard tunnel/router security group.');
        }

        return [
            'cloud_account' => [
                'workload_security_group_id' => $securityGroupId,
                'key_name' => $keyName,
            ],
        ];
    }
}
