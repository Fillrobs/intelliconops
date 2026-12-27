<?php

namespace Database\Seeders;

use App\Models\Blueprint;
use App\Services\BlueprintWorkflowValidator;
use App\Services\WorkflowDraftAssistant;
use Illuminate\Database\Seeder;

class BlueprintSeeder extends Seeder
{
    public function run(): void
    {
        $blueprints = [
            [
                'name' => 'azure-linux-vm',
                'label' => 'Linux Virtual Machine',
                'category' => 'Compute',
                'description' => "Provision an Ubuntu 24.04 LTS virtual machine on Azure with configurable size, disk, and networking. Includes optional Ansible baseline configuration.\n\n**Post-provision:** the VM is registered in inventory, tagged, and ready for SSH access.",
                'version' => '1.0.0',
                'provider' => 'azure',
                'icon' => 'bi-ubuntu',
                'requires_approval' => false,
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                            'title' => 'VM Name',
                            'description' => 'Lowercase hostname, 3-63 characters.',
                            'minLength' => 3,
                            'maxLength' => 63,
                            'pattern' => '^[a-z][a-z0-9-]{2,62}$',
                        ],
                        'size' => [
                            'type' => 'string',
                            'title' => 'VM Size',
                            'description' => 'Azure VM SKU. Filtered by region availability.',
                            'default' => 'Standard_B2s',
                        ],
                        'image' => [
                            'type' => 'string',
                            'title' => 'OS Image',
                            'description' => 'Publisher:Offer:SKU:Version URN.',
                            'default' => 'Canonical:ubuntu-24_04-lts:server:latest',
                        ],
                        'os_disk_gb' => [
                            'type' => 'integer',
                            'title' => 'OS Disk (GB)',
                            'minimum' => 30,
                            'maximum' => 2048,
                            'default' => 32,
                        ],
                        'subnet_id' => [
                            'type' => 'string',
                            'title' => 'Subnet Resource ID',
                            'description' => 'Azure resource ID of the target subnet.',
                        ],
                        'public_ip' => [
                            'type' => 'boolean',
                            'title' => 'Public IP',
                            'description' => 'Attach a static public IP address.',
                            'default' => false,
                        ],
                        'run_ansible' => [
                            'type' => 'boolean',
                            'title' => 'Run Ansible baseline',
                            'description' => 'Apply the standard OS hardening playbook after provisioning.',
                            'default' => false,
                        ],
                    ],
                    'required' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id'],
                ],
                'defaults' => [
                    'size' => 'Standard_B2s',
                    'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
                    'os_disk_gb' => 32,
                    'public_ip' => false,
                    'run_ansible' => false,
                ],
                'ui_hints' => [
                    'order' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id', 'public_ip', 'run_ansible'],
                ],
                'day2_actions' => ['start', 'stop', 'restart', 'delete', 'sync', 'console'],
                'sort_order' => 1,
            ],
            [
                'name' => 'azure-windows-vm',
                'label' => 'Windows Virtual Machine',
                'category' => 'Compute',
                'description' => "Provision a Windows Server 2022 Datacenter VM on Azure. Supports RDP access via public IP and standard managed disk.\n\n**Post-provision:** the VM is domain-joined (if configured) and registered in inventory.",
                'version' => '1.0.0',
                'provider' => 'azure',
                'icon' => 'bi-windows',
                'requires_approval' => true,
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                            'title' => 'VM Name',
                            'minLength' => 3,
                            'maxLength' => 15,
                            'pattern' => '^[a-zA-Z][a-zA-Z0-9-]{2,14}$',
                        ],
                        'size' => [
                            'type' => 'string',
                            'title' => 'VM Size',
                            'default' => 'Standard_D2s_v5',
                        ],
                        'image' => [
                            'type' => 'string',
                            'title' => 'OS Image',
                            'default' => 'MicrosoftWindowsServer:WindowsServer:2022-Datacenter:latest',
                        ],
                        'os_disk_gb' => [
                            'type' => 'integer',
                            'title' => 'OS Disk (GB)',
                            'minimum' => 128,
                            'maximum' => 4096,
                            'default' => 128,
                        ],
                        'subnet_id' => [
                            'type' => 'string',
                            'title' => 'Subnet Resource ID',
                        ],
                        'public_ip' => [
                            'type' => 'boolean',
                            'title' => 'Public IP (RDP)',
                            'default' => true,
                        ],
                    ],
                    'required' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id'],
                ],
                'defaults' => [
                    'size' => 'Standard_D2s_v5',
                    'image' => 'MicrosoftWindowsServer:WindowsServer:2022-Datacenter:latest',
                    'os_disk_gb' => 128,
                    'public_ip' => true,
                ],
                'ui_hints' => [
                    'order' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id', 'public_ip'],
                ],
                'day2_actions' => ['start', 'stop', 'restart', 'delete', 'sync', 'console'],
                'sort_order' => 2,
            ],
            [
                'name' => 'gcp-linux-vm',
                'label' => 'Linux Virtual Machine (GCP)',
                'category' => 'Compute',
                'description' => "Provision an Ubuntu 24.04 LTS Compute Engine instance on Google Cloud Platform with configurable machine type, disk, and VPC subnet.\n\n**Post-provision:** the instance is tagged, registered in inventory, and ready for SSH access.",
                'version' => '1.0.0',
                'provider' => 'gcp',
                'icon' => 'bi-ubuntu',
                'requires_approval' => false,
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                            'title' => 'Instance Name',
                            'description' => 'Lowercase name, 3-63 characters. Must match GCP naming rules.',
                            'minLength' => 3,
                            'maxLength' => 63,
                            'pattern' => '^[a-z][a-z0-9-]{2,62}$',
                        ],
                        'size' => [
                            'type' => 'string',
                            'title' => 'Machine Type',
                            'description' => 'GCP Compute Engine machine type.',
                            'default' => 'e2-small',
                        ],
                        'image' => [
                            'type' => 'string',
                            'title' => 'Image Family',
                            'description' => 'Image family name from ubuntu-os-cloud project.',
                            'default' => 'ubuntu-2404-lts-amd64',
                        ],
                        'os_disk_gb' => [
                            'type' => 'integer',
                            'title' => 'Boot Disk (GB)',
                            'minimum' => 10,
                            'maximum' => 2000,
                            'default' => 20,
                        ],
                        'subnet_id' => [
                            'type' => 'string',
                            'title' => 'VPC Subnet Name',
                            'description' => 'GCP subnet name or self-link.',
                        ],
                        'disk_encryption_key' => [
                            'type' => 'string',
                            'title' => 'Customer-managed KMS key',
                            'description' => 'Cloud KMS crypto-key resource name for the boot disk.',
                        ],
                        'public_ip' => [
                            'type' => 'boolean',
                            'title' => 'External IP',
                            'description' => 'Attach an ephemeral external IP address.',
                            'default' => false,
                        ],
                    ],
                    'required' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id', 'disk_encryption_key'],
                ],
                'defaults' => [
                    'size' => 'e2-small',
                    'image' => 'ubuntu-2404-lts-amd64',
                    'os_disk_gb' => 20,
                    'public_ip' => false,
                ],
                'ui_hints' => [
                    'order' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id', 'disk_encryption_key', 'public_ip'],
                ],
                'day2_actions' => ['start', 'stop', 'restart', 'delete', 'sync'],
                'sort_order' => 3,
            ],
        ];

        foreach ($blueprints as $blueprint) {
            $bp = Blueprint::firstOrCreate(
                ['name' => $blueprint['name']],
                array_merge($blueprint, ['status' => 'published', 'catalogue_review_required' => true, 'governance_required' => true])
            );

            // Create the initial published version snapshot if none exist
            if ($bp->wasRecentlyCreated) {
                $bp->versions()->create([
                    'version' => $bp->version,
                    'status' => 'published',
                    'schema' => $bp->schema,
                    'defaults' => $bp->defaults,
                    'ui_hints' => $bp->ui_hints,
                    'day2_actions' => $bp->day2_actions,
                    'change_log' => 'Initial published version.',
                    'created_by' => null,
                    'published_at' => now(),
                ]);
            }
        }

        $linux = Blueprint::where('name', 'azure-linux-vm')->firstOrFail();
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Ubuntu VM and configure it as an Nginx web server.');
        $workflowChecksum = app(BlueprintWorkflowValidator::class)->checksum($workflow);
        $webServer = Blueprint::firstOrCreate(
            ['name' => 'azure-linux-web-server'],
            [
                'label' => 'Linux Web Server',
                'category' => 'Applications',
                'description' => 'Provision an Ubuntu virtual machine, wait for SSH, configure Nginx through a versioned Ansible playbook, and verify the HTTP service.',
                'version' => '1.0.0',
                'status' => 'published',
                'catalogue_review_required' => true,
                'governance_required' => true,
                'provider' => 'azure',
                'icon' => 'bi-globe2',
                'requires_approval' => true,
                'schema' => $linux->schema,
                'defaults' => [...($linux->defaults ?? []), 'run_ansible' => false],
                'ui_hints' => $linux->ui_hints,
                'day2_actions' => $linux->day2_actions,
                'workflow_definition' => $workflow,
                'sort_order' => 1,
            ],
        );
        if (! $webServer->wasRecentlyCreated) {
            return;
        }
        $webServer->versions()->create(
            [
                'version' => '1.0.0',
                'status' => 'published',
                'schema' => $webServer->schema,
                'defaults' => $webServer->defaults,
                'ui_hints' => $webServer->ui_hints,
                'day2_actions' => $webServer->day2_actions,
                'workflow_definition' => $workflow,
                'workflow_checksum' => $workflowChecksum,
                'change_log' => 'Initial executable web-server workflow.',
                'created_by' => null,
                'published_at' => now(),
            ],
        );
    }
}
