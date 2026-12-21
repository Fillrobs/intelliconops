<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class WorkflowDraftAssistant
{
    private string $source = 'safe_local_assistant';

    public function generate(string $prompt): array
    {
        if (filled(config('services.workflow_authoring.url'))) {
            $response = Http::withToken(config('services.workflow_authoring.token'))
                ->acceptJson()
                ->timeout(90)
                ->post(config('services.workflow_authoring.url'), [
                    'prompt' => $prompt,
                    'contract' => [
                        'version' => 1,
                        'supported_step_types' => BlueprintWorkflowValidator::TYPES,
                        'requirements' => [
                            'Return workflow_definition as JSON.',
                            'Use fully-qualified ansible.builtin module names.',
                            'Make tasks idempotent and include a health validation step.',
                            'Never include credentials, private keys, tokens, or local execution.',
                            'When infrastructure provisioning is requested, OpenTofu must be the first and only opentofu step.',
                            'OpenTofu config must contain module_key, module_version 1.0.0, and controlled inputs; allowed modules are aws/linux_vm, azure/linux_vm, and gcp/linux_vm.',
                            'Reference safe infrastructure outputs in later steps with {{ steps.STEP_KEY.outputs.OUTPUT_NAME }}.',
                        ],
                    ],
                ]);
            if ($response->failed() || ! is_array($response->json('workflow_definition'))) {
                throw new RuntimeException('The configured workflow authoring service did not return a valid workflow definition.');
            }
            $this->source = 'configured_ai_service';

            return $response->json('workflow_definition');
        }

        $apache = str_contains(strtolower($prompt), 'apache');
        $package = $apache ? 'apache2' : 'nginx';
        $service = $apache ? 'apache2' : 'nginx';

        $playbook = <<<YAML
---
- name: Configure {$service} web server
  hosts: all
  become: true
  gather_facts: true
  tasks:
    - name: Wait for cloud-init
      ansible.builtin.command: cloud-init status --wait
      changed_when: false

    - name: Install {$package}
      ansible.builtin.package:
        name: {$package}
        state: present

    - name: Publish service landing page
      ansible.builtin.copy:
        dest: /var/www/html/index.html
        content: "IntelliconOps managed web service\\n"
        owner: root
        group: root
        mode: "0644"

    - name: Enable and start {$service}
      ansible.builtin.service:
        name: {$service}
        enabled: true
        state: started
YAML;

        return [
            'version' => 1,
            'steps' => [
                [
                    'key' => 'wait_for_guest',
                    'name' => 'Wait for SSH readiness',
                    'type' => 'guest_ready',
                    'timeout_seconds' => 300,
                    'retries' => 1,
                    'on_failure' => 'fail',
                    'outputs' => ['reachable' => 'boolean'],
                    'config' => ['port' => 22],
                ],
                [
                    'key' => 'configure_web_server',
                    'name' => 'Configure web server',
                    'type' => 'ansible',
                    'timeout_seconds' => 600,
                    'retries' => 1,
                    'on_failure' => 'fail',
                    'depends_on' => ['wait_for_guest'],
                    'inputs' => ['host' => 'vm.address'],
                    'outputs' => ['changed' => 'boolean', 'output' => 'redacted_text'],
                    'config' => ['playbook' => $playbook, 'variables' => []],
                ],
                [
                    'key' => 'verify_web_service',
                    'name' => 'Verify HTTP service',
                    'type' => 'health_check',
                    'timeout_seconds' => 60,
                    'retries' => 2,
                    'on_failure' => 'fail',
                    'depends_on' => ['configure_web_server'],
                    'outputs' => ['status' => 'integer'],
                    'config' => ['path' => '/', 'port' => 80, 'expected_status' => 200],
                ],
                [
                    'key' => 'announce_ready',
                    'name' => 'Publish completion event',
                    'type' => 'notification',
                    'timeout_seconds' => 10,
                    'retries' => 0,
                    'on_failure' => 'continue',
                    'depends_on' => ['verify_web_service'],
                    'config' => ['message' => 'Web service configuration completed and passed its health check.'],
                ],
            ],
        ];
    }

    public function source(): string
    {
        return $this->source;
    }
}
