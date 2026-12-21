<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class IacModuleCatalog
{
    private const MODULES = [
        [
            'module_key' => 'aws/linux_vm',
            'module_version' => '1.0.0',
            'engine' => 'opentofu',
            'provider' => 'aws',
            'os_family' => 'linux',
            'description' => 'Create one Ubuntu Linux EC2 instance in an existing subnet and security group.',
            'capabilities' => ['compute', 'linux', 'virtual-machine'],
            'risk' => 'medium',
            'inputs' => [
                ['name' => 'region', 'required' => true, 'description' => 'AWS region selected by the VM group.'],
                ['name' => 'name', 'required' => true, 'description' => 'EC2 instance name.'],
                ['name' => 'instance_type', 'required' => true, 'description' => 'Approved EC2 instance type.'],
                ['name' => 'image', 'required' => true, 'description' => 'Approved image key; currently ubuntu-24.04.'],
                ['name' => 'subnet_id', 'required' => true, 'description' => 'Existing subnet ID.'],
                ['name' => 'security_group_id', 'required' => true, 'description' => 'Dedicated workload security group configured on the selected AWS connection.', 'binding' => '{{ platform.cloud_account.workload_security_group_id }}'],
                ['name' => 'key_name', 'required' => true, 'description' => 'Existing EC2 key pair configured for the selected AWS connection.', 'binding' => '{{ platform.cloud_account.key_name }}'],
                ['name' => 'associate_public_ip', 'required' => false, 'description' => 'Whether to associate a public IPv4 address; false by default.'],
                ['name' => 'root_volume_gb', 'required' => false, 'description' => 'Root volume size from 16 to 1024 GiB.'],
                ['name' => 'tags', 'required' => false, 'description' => 'Non-sensitive resource tags.'],
            ],
            'outputs' => ['resource_id', 'resource_name', 'private_ip', 'public_ip', 'hostname'],
        ],
        [
            'module_key' => 'azure/linux_vm',
            'module_version' => '1.0.0',
            'engine' => 'opentofu',
            'provider' => 'azure',
            'os_family' => 'linux',
            'description' => 'Create one Ubuntu Linux Azure VM and network interface in an existing subnet.',
            'capabilities' => ['compute', 'linux', 'virtual-machine'],
            'risk' => 'medium',
            'inputs' => [
                ['name' => 'region', 'required' => true, 'description' => 'Azure region selected by the VM group.'],
                ['name' => 'resource_group_name', 'required' => true, 'description' => 'Existing Azure resource group.'],
                ['name' => 'name', 'required' => true, 'description' => 'Azure VM name.'],
                ['name' => 'size', 'required' => true, 'description' => 'Approved and preflighted Azure VM size.'],
                ['name' => 'image', 'required' => true, 'description' => 'Approved image key; currently ubuntu-24.04.'],
                ['name' => 'subnet_id', 'required' => true, 'description' => 'Existing subnet resource ID from the selected subscription.'],
                ['name' => 'ssh_key_reference', 'required' => true, 'description' => 'Approved platform SSH key reference; currently platform-automation.'],
                ['name' => 'associate_public_ip', 'required' => false, 'description' => 'Whether to create a public IPv4 address; false by default.'],
                ['name' => 'root_volume_gb', 'required' => false, 'description' => 'OS disk size from 30 to 2048 GiB.'],
                ['name' => 'tags', 'required' => false, 'description' => 'Non-sensitive resource tags.'],
            ],
            'outputs' => ['resource_id', 'resource_name', 'private_ip', 'public_ip', 'hostname'],
            'standards' => [
                'profile' => 'Azure Linux workload golden path',
                'naming_pattern' => '^(dev|test|stage|prod)-[a-z0-9]+(?:-[a-z0-9]+)*-[0-9]{2}$',
                'schema_properties' => [
                    'name' => ['type' => 'string', 'title' => 'VM name', 'description' => 'Use <environment>-<service>-<instance>, for example prod-payments-api-01.'],
                    'size' => ['type' => 'string', 'title' => 'Azure VM size'],
                    'image' => ['type' => 'string', 'title' => 'Approved OS image'],
                    'os_disk_gb' => ['type' => 'integer', 'title' => 'OS disk (GB)'],
                    'public_ip' => ['type' => 'boolean', 'title' => 'Public IP', 'description' => 'Private by default; public exposure requires explicit plan review.'],
                    'environment' => ['type' => 'string', 'title' => 'Environment'],
                    'service' => ['type' => 'string', 'title' => 'Service'],
                    'owner' => ['type' => 'string', 'title' => 'Owner'],
                    'cost_centre' => ['type' => 'string', 'title' => 'Cost centre'],
                ],
                'required_metadata' => ['environment', 'service', 'owner', 'cost_centre'],
                'defaults' => [
                    'size' => 'Standard_B2s',
                    'image' => 'ubuntu-24.04',
                    'os_disk_gb' => 32,
                    'public_ip' => false,
                ],
                'input_bindings' => [
                    'image' => 'ubuntu-24.04',
                    'ssh_key_reference' => 'platform-automation',
                    'associate_public_ip' => '{{ inputs.public_ip }}',
                    'root_volume_gb' => '{{ inputs.os_disk_gb }}',
                ],
                'managed_tags' => [
                    'environment' => '{{ inputs.environment }}',
                    'service' => '{{ inputs.service }}',
                    'owner' => '{{ inputs.owner }}',
                    'cost-centre' => '{{ inputs.cost_centre }}',
                    'managed-by' => 'intelliconops',
                    'provisioned-with' => 'opentofu',
                ],
            ],
        ],
        [
            'module_key' => 'gcp/linux_vm',
            'module_version' => '1.0.0',
            'engine' => 'opentofu',
            'provider' => 'gcp',
            'os_family' => 'linux',
            'description' => 'Create one Ubuntu Linux Compute Engine instance in an existing regional subnetwork.',
            'capabilities' => ['compute', 'linux', 'virtual-machine'],
            'risk' => 'medium',
            'inputs' => [
                ['name' => 'project_id', 'required' => true, 'description' => 'Project configured on the selected GCP connection.', 'binding' => '{{ platform.cloud_account.project_id }}'],
                ['name' => 'region', 'required' => true, 'description' => 'GCP region selected by the VM group.'],
                ['name' => 'zone', 'required' => true, 'description' => 'Platform-selected zone within the requested region.', 'binding' => '{{ platform.cloud_account.zone }}'],
                ['name' => 'name', 'required' => true, 'description' => 'Compute Engine instance name.'],
                ['name' => 'machine_type', 'required' => true, 'description' => 'Approved E2 machine type.'],
                ['name' => 'image', 'required' => true, 'description' => 'Approved image key; currently ubuntu-24.04.'],
                ['name' => 'subnetwork', 'required' => true, 'description' => 'Existing subnetwork in the selected project and region.'],
                ['name' => 'service_account_email', 'required' => true, 'description' => 'VM service account configured on the selected connection.', 'binding' => '{{ platform.cloud_account.service_account_email }}'],
                ['name' => 'ssh_key_reference', 'required' => true, 'description' => 'Approved platform SSH key reference; currently platform-automation.'],
                ['name' => 'disk_encryption_key', 'required' => true, 'description' => 'Customer-managed Cloud KMS crypto-key resource name.', 'binding' => '{{ platform.cloud_account.disk_encryption_key }}'],
                ['name' => 'associate_public_ip', 'required' => false, 'description' => 'Whether to create a public IPv4 address; false by default.'],
                ['name' => 'root_volume_gb', 'required' => false, 'description' => 'Boot disk size from 10 to 2048 GiB.'],
                ['name' => 'labels', 'required' => false, 'description' => 'Non-sensitive resource labels.'],
            ],
            'outputs' => ['resource_id', 'resource_name', 'private_ip', 'public_ip', 'hostname'],
        ],
    ];

    public function all(): Collection
    {
        return collect(self::MODULES);
    }

    public function retrieve(?string $provider = null, ?string $osFamily = null): Collection
    {
        return $this->all()
            ->when($provider, fn (Collection $modules) => $modules->where('provider', $provider))
            ->when($osFamily, fn (Collection $modules) => $modules->where('os_family', $osFamily))
            ->values();
    }

    public function find(string $moduleKey, string $moduleVersion): ?array
    {
        return $this->all()->first(fn (array $module) => $module['module_key'] === $moduleKey
            && $module['module_version'] === $moduleVersion);
    }

    public function validateSelection(string $moduleKey, string $moduleVersion, string $provider, string $osFamily = 'linux'): array
    {
        $module = $this->find($moduleKey, $moduleVersion);
        if (! $module) {
            throw ValidationException::withMessages([
                'workflow_definition' => 'Generated OpenTofu steps must select an indexed, approved module and version.',
            ]);
        }
        if ($module['provider'] !== $provider || $module['os_family'] !== $osFamily) {
            throw ValidationException::withMessages([
                'workflow_definition' => "Generated OpenTofu module {$moduleKey} does not match the requested {$provider} {$osFamily} target.",
            ]);
        }

        return $module;
    }

    public function references(Collection $modules): array
    {
        return $modules->map(fn (array $module) => [
            'module_key' => $module['module_key'],
            'module_version' => $module['module_version'],
            'checksum' => hash('sha256', json_encode($module, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        ])->values()->all();
    }
}
