<?php

namespace App\Services;

use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkflowDemonstrationService
{
    public const PROVIDERS = ['azure', 'aws', 'gcp', 'mock', 'hyperv'];

    public const VERSION = '1.0.0';

    public function __construct(
        private readonly BlueprintWorkflowValidator $blueprintWorkflows,
        private readonly AutomationWorkflowPublicationService $publication,
    ) {}

    public function install(string $provider, User $administrator): AutomationWorkflowVersion
    {
        $this->validateProvider($provider);
        if (! $administrator->hasPermission('*')) {
            throw new AuthorizationException('Only administrators can install the demonstration Workflow.');
        }

        return DB::transaction(function () use ($provider, $administrator): AutomationWorkflowVersion {
            $components = collect($this->componentDefinitions())
                ->mapWithKeys(fn (array $definition, string $key) => [
                    $key => $this->installBlueprint($provider, $key, $definition, $administrator),
                ]);
            $workflow = AutomationWorkflow::firstOrCreate(
                ['name' => $this->workflowName($provider)],
                [
                    'label' => 'Apache Hello World Demonstration ('.strtoupper($provider).')',
                    'description' => 'Gathers Linux facts, installs Apache, deploys a governed Hello World page, and verifies its HTTP response.',
                    'version' => 1,
                    'status' => 'draft',
                    'created_by' => $administrator->id,
                    'updated_by' => $administrator->id,
                ],
            );
            $existing = $workflow->versions()->where('version', 1)->first();
            if ($existing?->is_published) {
                $expectedIds = $components->pluck('id')->values()->all();
                if ($existing->steps()->orderBy('sequence')->pluck('blueprint_version_id')->all() !== $expectedIds) {
                    $this->fail('The installed demonstration Workflow does not reference the expected immutable Blueprint versions.');
                }

                return $existing->fresh(['workflow', 'steps.blueprintVersion.blueprint']);
            }

            $version = $existing ?? $workflow->versions()->create([
                'version' => 1,
                'status' => AutomationWorkflowVersion::DRAFT,
                'input_schema' => $this->schema(),
                'definition_checksum' => str_repeat('0', 64),
                'created_by' => $administrator->id,
            ]);
            if ($version->status !== AutomationWorkflowVersion::DRAFT) {
                $this->fail('The existing demonstration Workflow version is not publishable.');
            }
            $version->steps()->delete();
            $version->steps()->createMany([
                [
                    'blueprint_version_id' => $components['gather_facts']->id,
                    'step_key' => 'gather_facts',
                    'name' => 'Gather Facts',
                    'sequence' => 0,
                    'input_mapping' => [],
                    'retry_policy' => ['max_attempts' => 3, 'backoff_seconds' => 15],
                    'timeout_seconds' => 300,
                ],
                [
                    'blueprint_version_id' => $components['install_apache']->id,
                    'step_key' => 'install_apache',
                    'name' => 'Install Apache',
                    'sequence' => 1,
                    'approval_required' => true,
                    'retry_policy' => ['max_attempts' => 2, 'backoff_seconds' => 30],
                    'timeout_seconds' => 900,
                    'input_mapping' => [
                        'package_manager' => '{{ steps.gather_facts.outputs.package_manager }}',
                        'service_name' => 'apache2',
                    ],
                ],
                [
                    'blueprint_version_id' => $components['deploy_hello_world']->id,
                    'step_key' => 'deploy_hello_world',
                    'name' => 'Deploy Hello World',
                    'sequence' => 2,
                    'approval_required' => true,
                    'retry_policy' => ['max_attempts' => 2, 'backoff_seconds' => 30],
                    'timeout_seconds' => 600,
                    'input_mapping' => [
                        'service_name' => '{{ steps.install_apache.outputs.service_name }}',
                        'service_state' => '{{ steps.install_apache.outputs.service_state }}',
                    ],
                ],
                [
                    'blueprint_version_id' => $components['verify_website']->id,
                    'step_key' => 'verify_website',
                    'name' => 'Verify Website',
                    'sequence' => 3,
                    'retry_policy' => ['max_attempts' => 3, 'backoff_seconds' => 15],
                    'timeout_seconds' => 120,
                    'input_mapping' => [
                        'expected_content' => '{{ steps.deploy_hello_world.outputs.expected_content }}',
                        'path' => '{{ steps.deploy_hello_world.outputs.path }}',
                    ],
                ],
            ]);

            if ($components->contains(fn (BlueprintVersion $component) => ! $component->isExecutionEligible())) {
                return $version->fresh(['workflow', 'steps.blueprintVersion.blueprint']);
            }

            return $this->publication->publish(
                $version,
                $administrator,
                'Initial four-Blueprint Apache Hello World demonstration.',
            );
        });
    }

    public function published(string $provider): ?AutomationWorkflowVersion
    {
        $this->validateProvider($provider);

        return AutomationWorkflowVersion::query()
            ->with(['workflow', 'steps.blueprintVersion.blueprint'])
            ->where('status', AutomationWorkflowVersion::PUBLISHED)
            ->whereHas('workflow', fn ($query) => $query->where('name', $this->workflowName($provider)))
            ->orderByDesc('version')
            ->first();
    }

    private function installBlueprint(
        string $provider,
        string $key,
        array $definition,
        User $administrator,
    ): BlueprintVersion {
        $workflow = $this->blueprintWorkflows->validate($definition['workflow']);
        $checksum = $this->blueprintWorkflows->checksum($workflow);
        $name = "{$provider}-workflow-demo-".str_replace('_', '-', $key);
        $blueprint = Blueprint::firstOrCreate(['name' => $name], [
            'label' => $definition['label'].' ('.strtoupper($provider).')',
            'category' => 'Workflow Components',
            'description' => $definition['description'],
            'version' => self::VERSION,
            'status' => 'published',
            'catalogue_review_required' => true,
            'governance_required' => true,
            'provider' => $provider,
            'schema' => $definition['input_schema'],
            'output_schema' => $definition['output_schema'],
            'defaults' => [],
            'ui_hints' => ['order' => array_keys($definition['input_schema']['properties'])],
            'day2_actions' => [],
            'requires_approval' => $definition['requires_approval'],
            'icon' => $definition['icon'],
            'sort_order' => $definition['sort_order'],
            'workflow_definition' => $workflow,
        ]);
        $version = $blueprint->versions()->where('version', self::VERSION)->first();
        if ($version) {
            $matches = $blueprint->provider === $provider
                && $version->status === 'published'
                && $this->canonicalize($version->schema) === $this->canonicalize($definition['input_schema'])
                && $this->canonicalize($version->output_schema) === $this->canonicalize($definition['output_schema'])
                && hash_equals((string) $version->workflow_checksum, (string) $checksum);
            if (! $matches) {
                $this->fail("Blueprint '{$name}' v".self::VERSION.' already exists with a different immutable definition.');
            }

            return $version;
        }
        if (! $blueprint->wasRecentlyCreated) {
            $this->fail("Blueprint '{$name}' already exists without the expected immutable version.");
        }

        return $blueprint->versions()->create([
            'version' => self::VERSION,
            'status' => 'published',
            'schema' => $definition['input_schema'],
            'output_schema' => $definition['output_schema'],
            'defaults' => [],
            'ui_hints' => ['order' => array_keys($definition['input_schema']['properties'])],
            'day2_actions' => [],
            'workflow_definition' => $workflow,
            'workflow_checksum' => $checksum,
            'change_log' => 'Initial Apache Hello World Workflow component.',
            'created_by' => $administrator->id,
            'published_at' => now(),
        ]);
    }

    private function workflowName(string $provider): string
    {
        return "{$provider}-apache-hello-world-demo";
    }

    private function validateProvider(string $provider): void
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            $this->fail('The demonstration provider must be one of: '.implode(', ', self::PROVIDERS).'.');
        }
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item) => $this->canonicalize($item), $value);
        }

        ksort($value, SORT_STRING);

        return array_map(fn (mixed $item) => $this->canonicalize($item), $value);
    }

    private function schema(array $properties = [], array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    private function componentDefinitions(): array
    {
        return [
            'gather_facts' => [
                'label' => 'Gather Linux Facts',
                'description' => 'Collects the bounded operating-system and package-manager facts required by later steps.',
                'input_schema' => $this->schema(),
                'output_schema' => $this->schema([
                    'operating_system' => ['type' => 'string'],
                    'package_manager' => ['type' => 'string'],
                ], ['operating_system', 'package_manager']),
                'requires_approval' => false,
                'icon' => 'bi-search',
                'sort_order' => 10,
                'workflow' => $this->ansibleWorkflow('gather_linux_facts', 'Gather Linux facts', <<<'YAML'
---
- name: Gather bounded Linux facts
  hosts: all
  gather_facts: true
  tasks:
    - name: Publish Workflow facts
      ansible.builtin.set_fact:
        intellicon_outputs:
          operating_system: "{{ ansible_distribution }} {{ ansible_distribution_version }}"
          package_manager: "{{ ansible_facts.pkg_mgr }}"
YAML, [
                    'operating_system' => 'Linux',
                    'package_manager' => 'apt',
                ]),
            ],
            'install_apache' => [
                'label' => 'Install Apache',
                'description' => 'Installs, enables, and starts Apache on an existing Debian or Ubuntu VM.',
                'input_schema' => $this->schema([
                    'package_manager' => ['type' => 'string'],
                    'service_name' => ['type' => 'string'],
                ], ['package_manager', 'service_name']),
                'output_schema' => $this->schema([
                    'package_manager' => ['type' => 'string'],
                    'service_name' => ['type' => 'string'],
                    'service_state' => ['type' => 'string'],
                ], ['package_manager', 'service_name', 'service_state']),
                'requires_approval' => true,
                'icon' => 'bi-box-arrow-in-down',
                'sort_order' => 20,
                'workflow' => $this->ansibleWorkflow('install_apache', 'Install and start Apache', <<<'YAML'
---
- name: Install and start Apache
  hosts: all
  become: true
  gather_facts: false
  tasks:
    - name: Install Apache package
      ansible.builtin.package:
        name: "{{ service_name }}"
        state: present
    - name: Enable and start Apache
      ansible.builtin.service:
        name: "{{ service_name }}"
        enabled: true
        state: started
    - name: Publish Apache service state
      ansible.builtin.set_fact:
        intellicon_outputs:
          package_manager: "{{ package_manager }}"
          service_name: "{{ service_name }}"
          service_state: running
YAML, [
                    'package_manager' => '{{ inputs.package_manager }}',
                    'service_name' => '{{ inputs.service_name }}',
                    'service_state' => 'running',
                ], [
                    'package_manager' => '{{ inputs.package_manager }}',
                    'service_name' => '{{ inputs.service_name }}',
                ]),
            ],
            'deploy_hello_world' => [
                'label' => 'Deploy Hello World',
                'description' => 'Publishes the governed demonstration page after confirming Apache is running.',
                'input_schema' => $this->schema([
                    'service_name' => ['type' => 'string'],
                    'service_state' => ['type' => 'string'],
                ], ['service_name', 'service_state']),
                'output_schema' => $this->schema([
                    'deployment_path' => ['type' => 'string'],
                    'expected_content' => ['type' => 'string'],
                    'path' => ['type' => 'string'],
                ], ['deployment_path', 'expected_content', 'path']),
                'requires_approval' => true,
                'icon' => 'bi-file-earmark-code',
                'sort_order' => 30,
                'workflow' => $this->ansibleWorkflow('deploy_hello_world', 'Deploy Hello World page', <<<'YAML'
---
- name: Deploy the IntelliconOps Hello World page
  hosts: all
  become: true
  gather_facts: false
  tasks:
    - name: Confirm Apache is running
      ansible.builtin.assert:
        that:
          - service_state == "running"
        fail_msg: Apache must be running before content is deployed.
    - name: Publish Hello World page
      ansible.builtin.copy:
        dest: /var/www/html/index.html
        content: |
          <!doctype html>
          <html><body><h1>Hello World confirmed</h1><p>Automated by IntelliconOps.</p></body></html>
        owner: root
        group: root
        mode: "0644"
    - name: Publish deployment evidence
      ansible.builtin.set_fact:
        intellicon_outputs:
          deployment_path: /var/www/html/index.html
          expected_content: Hello World confirmed
          path: /
YAML, [
                    'deployment_path' => '/var/www/html/index.html',
                    'expected_content' => 'Hello World confirmed',
                    'path' => '/',
                ], [
                    'service_name' => '{{ inputs.service_name }}',
                    'service_state' => '{{ inputs.service_state }}',
                ]),
            ],
            'verify_website' => [
                'label' => 'Verify Hello World Website',
                'description' => 'Requires HTTP 200 and the exact governed Hello World confirmation text.',
                'input_schema' => $this->schema([
                    'expected_content' => ['type' => 'string'],
                    'path' => ['type' => 'string'],
                ], ['expected_content', 'path']),
                'output_schema' => $this->schema([
                    'content_confirmed' => ['type' => 'boolean'],
                    'http_status' => ['type' => 'integer'],
                    'url' => ['type' => 'string'],
                ], ['content_confirmed', 'http_status', 'url']),
                'requires_approval' => false,
                'icon' => 'bi-check2-circle',
                'sort_order' => 40,
                'workflow' => [
                    'version' => 1,
                    'steps' => [[
                        'key' => 'verify_website',
                        'name' => 'Verify HTTP 200 and Hello World content',
                        'type' => 'health_check',
                        'depends_on' => [],
                        'timeout_seconds' => 60,
                        'retries' => 2,
                        'on_failure' => 'fail',
                        'config' => [
                            'path' => '{{ inputs.path }}',
                            'port' => 80,
                            'expected_status' => 200,
                            'expected_content' => '{{ inputs.expected_content }}',
                        ],
                    ]],
                ],
            ],
        ];
    }

    private function ansibleWorkflow(
        string $key,
        string $name,
        string $playbook,
        array $mockOutputs,
        array $variables = [],
    ): array {
        return [
            'version' => 1,
            'steps' => [[
                'key' => $key,
                'name' => $name,
                'type' => 'ansible',
                'depends_on' => [],
                'timeout_seconds' => 300,
                'retries' => 1,
                'on_failure' => 'fail',
                'config' => [
                    'playbook' => $playbook,
                    'variables' => $variables,
                    'mock_declared_outputs' => $mockOutputs,
                ],
            ]],
        ];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['workflow_demonstration' => $message]);
    }
}
