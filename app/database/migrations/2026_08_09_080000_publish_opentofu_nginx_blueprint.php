<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const NAME = 'azure-opentofu-nginx';

    private const VERSION = '1.0.0';

    public function up(): void
    {
        if (DB::table('blueprints')->where('name', self::NAME)->exists()) {
            return;
        }

        $schema = [
            'type' => 'object',
            'properties' => [
                'name' => [
                    'type' => 'string', 'title' => 'VM name',
                    'description' => 'Lowercase Azure VM hostname, 3-63 characters.',
                    'minLength' => 3, 'maxLength' => 63, 'pattern' => '^[a-z][a-z0-9-]{2,62}$',
                ],
                'size' => [
                    'type' => 'string', 'title' => 'VM size',
                    'description' => 'Filtered to sizes available in the selected Azure region.',
                    'default' => 'Standard_D2s_v3',
                ],
                'image' => [
                    'type' => 'string', 'title' => 'OS image',
                    'default' => 'Canonical:ubuntu-24_04-lts:server:latest',
                ],
                'os_disk_gb' => [
                    'type' => 'integer', 'title' => 'OS disk (GiB)',
                    'minimum' => 30, 'maximum' => 2048, 'default' => 32,
                ],
                'subnet_id' => [
                    'type' => 'string', 'title' => 'Subnet resource ID',
                    'description' => 'Choose an existing subnet discovered from the selected Azure connection.',
                ],
                'public_ip' => [
                    'type' => 'boolean', 'title' => 'Public IPv4 address',
                    'description' => 'Off by default; use the configured private connectivity path.',
                    'default' => false,
                ],
            ],
            'required' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id'],
        ];
        $defaults = [
            'size' => 'Standard_D2s_v3',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'os_disk_gb' => 32,
            'public_ip' => false,
            'run_ansible' => false,
        ];
        $uiHints = ['order' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id', 'public_ip']];
        $day2Actions = ['start', 'stop', 'restart', 'delete', 'sync', 'console'];
        $workflow = $this->workflow();
        $workflowJson = $this->encode($workflow);
        $now = now();
        $adminId = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')
            ->where('roles.name', 'administrator')->orderBy('users.id')->value('users.id');

        $blueprintId = DB::table('blueprints')->insertGetId([
            'name' => self::NAME,
            'label' => 'OpenTofu Nginx Web Server',
            'category' => 'Applications',
            'description' => 'Creates an Ubuntu VM from an approved OpenTofu saved plan, pauses for explicit infrastructure approval, configures Nginx through Ansible over private connectivity, and verifies HTTP.',
            'version' => self::VERSION,
            'status' => 'published',
            'provider' => 'azure',
            'schema' => $this->encode($schema),
            'defaults' => $this->encode($defaults),
            'ui_hints' => $this->encode($uiHints),
            'day2_actions' => $this->encode($day2Actions),
            'requires_approval' => true,
            'icon' => 'bi-boxes',
            'sort_order' => 1,
            'workflow_definition' => $workflowJson,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('blueprint_versions')->insert([
            'blueprint_id' => $blueprintId,
            'version' => self::VERSION,
            'status' => 'published',
            'schema' => $this->encode($schema),
            'defaults' => $this->encode($defaults),
            'ui_hints' => $this->encode($uiHints),
            'day2_actions' => $this->encode($day2Actions),
            'workflow_definition' => $workflowJson,
            'workflow_checksum' => hash('sha256', $workflowJson),
            'change_log' => 'Initial governed OpenTofu plan, approval, apply and Ansible workflow.',
            'created_by' => $adminId,
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $blueprintId = DB::table('blueprints')->where('name', self::NAME)->value('id');
        if ($blueprintId) {
            DB::table('blueprint_versions')->where('blueprint_id', $blueprintId)->delete();
            DB::table('blueprints')->where('id', $blueprintId)->delete();
        }
    }

    private function workflow(): array
    {
        return [
            'version' => 1,
            'steps' => [
                [
                    'key' => 'create_vm',
                    'name' => 'Create VM with OpenTofu',
                    'type' => 'opentofu',
                    'timeout_seconds' => 900,
                    'retries' => 0,
                    'on_failure' => 'fail',
                    'outputs' => [
                        'resource_id' => 'string', 'resource_name' => 'string',
                        'private_ip' => 'string', 'public_ip' => 'nullable_string', 'hostname' => 'string',
                    ],
                    'config' => [
                        'module_key' => 'azure/linux_vm',
                        'module_version' => '1.0.0',
                        'inputs' => [
                            'region' => '{{ inputs.region }}',
                            'resource_group_name' => '{{ inputs.resource_group_name }}',
                            'name' => '{{ inputs.name }}',
                            'size' => '{{ inputs.size }}',
                            'image' => 'ubuntu-24.04',
                            'subnet_id' => '{{ inputs.network.subnet_id }}',
                            'ssh_key_reference' => 'platform-automation',
                            'associate_public_ip' => '{{ inputs.network.public_ip }}',
                            'root_volume_gb' => '{{ inputs.os_disk_gb }}',
                            'tags' => ['environment' => 'demonstration', 'application' => 'nginx'],
                        ],
                    ],
                ],
                [
                    'key' => 'wait_for_guest',
                    'name' => 'Wait for private SSH readiness',
                    'type' => 'guest_ready',
                    'depends_on' => ['create_vm'],
                    'timeout_seconds' => 300,
                    'retries' => 1,
                    'on_failure' => 'fail',
                    'config' => ['port' => 22],
                ],
                [
                    'key' => 'configure_nginx',
                    'name' => 'Configure Nginx with Ansible',
                    'type' => 'ansible',
                    'depends_on' => ['wait_for_guest'],
                    'timeout_seconds' => 600,
                    'retries' => 1,
                    'on_failure' => 'fail',
                    'config' => [
                        'playbook' => $this->playbook(),
                        'variables' => [
                            'deployment_private_ip' => '{{ steps.create_vm.outputs.private_ip }}',
                        ],
                    ],
                ],
                [
                    'key' => 'verify_nginx',
                    'name' => 'Verify Nginx over the private network',
                    'type' => 'health_check',
                    'depends_on' => ['configure_nginx'],
                    'timeout_seconds' => 60,
                    'retries' => 2,
                    'on_failure' => 'fail',
                    'config' => ['path' => '/', 'port' => 80, 'expected_status' => 200],
                ],
            ],
        ];
    }

    private function playbook(): string
    {
        return <<<'YAML'
---
- name: Configure Nginx demonstration service
  hosts: all
  become: true
  gather_facts: true
  tasks:
    - name: Install Nginx
      ansible.builtin.package:
        name: nginx
        state: present

    - name: Publish the governed deployment page
      ansible.builtin.copy:
        dest: /var/www/html/index.html
        content: "IntelliconOps OpenTofu deployment at {{ deployment_private_ip }}\n"
        owner: root
        group: root
        mode: "0644"

    - name: Enable and start Nginx
      ansible.builtin.service:
        name: nginx
        enabled: true
        state: started
YAML;
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
};
