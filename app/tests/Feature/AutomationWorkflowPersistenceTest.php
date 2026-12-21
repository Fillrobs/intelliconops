<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Models\AutomationRun;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\RequestSnapshot;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\AutomationWorkflowPublicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use LogicException;
use Tests\TestCase;

class AutomationWorkflowPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_versioned_multi_blueprint_workflow_can_be_saved_and_loaded_in_order(): void
    {
        [$user, $blueprints] = $this->blueprintVersions();
        $workflow = AutomationWorkflow::create([
            'name' => 'configure-web-service',
            'label' => 'Configure web service',
            'description' => 'Gather facts, then configure the selected web service.',
            'version' => 1,
            'status' => 'draft',
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        $definition = [
            'input_schema' => $this->inputSchema(),
            'steps' => [
                ['key' => 'gather_facts', 'blueprint_version_id' => $blueprints[0]->id, 'sequence' => 0],
                ['key' => 'install_service', 'blueprint_version_id' => $blueprints[1]->id, 'sequence' => 1],
            ],
        ];
        $version = $workflow->versions()->create([
            'version' => 1,
            'status' => AutomationWorkflowVersion::DRAFT,
            'input_schema' => $this->inputSchema(),
            'definition_checksum' => hash('sha256', json_encode($definition, JSON_THROW_ON_ERROR)),
            'change_log' => 'Initial linear workflow.',
            'created_by' => $user->id,
        ]);
        $version->steps()->createMany([
            [
                'blueprint_version_id' => $blueprints[1]->id,
                'step_key' => 'install_service',
                'name' => 'Install web service',
                'sequence' => 1,
                'input_mapping' => [
                    'service_name' => '{{ workflow.inputs.service_name }}',
                    'package_manager' => '{{ steps.gather_facts.outputs.package_manager }}',
                ],
                'condition' => [
                    'source' => '{{ workflow.inputs.service_name }}',
                    'operator' => 'not_equals',
                    'value' => 'disabled',
                ],
                'approval_required' => true,
                'execution_target' => 'selected_vm',
            ],
            [
                'blueprint_version_id' => $blueprints[0]->id,
                'step_key' => 'gather_facts',
                'name' => 'Gather Linux facts',
                'sequence' => 0,
                'input_mapping' => [],
                'approval_required' => false,
                'execution_target' => 'selected_vm',
            ],
        ]);
        $version = app(AutomationWorkflowPublicationService::class)->publish($version, $user, 'Initial workflow.');

        $loaded = AutomationWorkflow::query()
            ->with(['currentVersion', 'versions.steps.blueprintVersion.blueprint'])
            ->findOrFail($workflow->id);
        $loadedVersion = $loaded->versions->first();

        $this->assertSame($version->id, $loaded->currentVersion->id);
        $this->assertTrue($loadedVersion->is_published);
        $this->assertSame(['gather_facts', 'install_service'], $loadedVersion->steps->pluck('step_key')->all());
        $this->assertSame([0, 1], $loadedVersion->steps->pluck('sequence')->all());
        $this->assertSame(
            $blueprints->pluck('id')->all(),
            $loadedVersion->steps->pluck('blueprint_version_id')->all(),
        );
        $this->assertSame(
            '{{ steps.gather_facts.outputs.package_manager }}',
            $loadedVersion->steps[1]->input_mapping['package_manager'],
        );
        $this->assertSame('not_equals', $loadedVersion->steps[1]->condition['operator']);
        $this->assertSame('disabled', $loadedVersion->steps[1]->condition['value']);
        $this->assertSame('published', $loadedVersion->steps[0]->blueprintVersion->status);
    }

    public function test_an_automation_run_persists_context_and_links_each_step_to_existing_job_evidence(): void
    {
        [$user, $blueprints] = $this->blueprintVersions();
        [$workflow, $version] = $this->publishedWorkflow($user, $blueprints);
        $vm = $this->virtualMachine($user);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $user->id,
            'action' => 'blueprint.execute',
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['package_manager' => 'apt']],
        ]);
        $snapshot = RequestSnapshot::create([
            'provisioning_job_id' => $job->id,
            'virtual_machine_id' => $vm->id,
            'blueprint_id' => $blueprints[0]->blueprint_id,
            'blueprint_version' => $blueprints[0]->version,
            'request_params' => ['blueprint_inputs' => []],
            'output_schema' => $blueprints[0]->output_schema,
            'workflow_definition' => $blueprints[0]->workflow_definition,
            'workflow_checksum' => $blueprints[0]->workflow_checksum,
            'effective_policy' => ['execution_mode' => 'existing_vm'],
            'approval_required' => 'auto-approved',
            'requested_by' => $user->id,
        ]);
        $run = AutomationRun::create([
            'automation_workflow_id' => $workflow->id,
            'automation_workflow_version_id' => $version->id,
            'virtual_machine_id' => $vm->id,
            'status' => 'running',
            'workflow_inputs' => ['service_name' => 'apache2'],
            'context' => [
                'workflow_inputs' => ['service_name' => 'apache2'],
                'steps' => ['gather_facts' => ['status' => 'succeeded', 'outputs' => ['package_manager' => 'apt']]],
            ],
            'started_by' => $user->id,
            'started_at' => now(),
        ]);
        $steps = $version->steps;
        $first = $run->stepRuns()->create([
            'automation_workflow_version_step_id' => $steps[0]->id,
            'provisioning_job_id' => $job->id,
            'request_snapshot_id' => $snapshot->id,
            'sequence' => 0,
            'status' => 'succeeded',
            'resolved_inputs' => [],
            'outputs' => ['package_manager' => 'apt'],
            'verification_status' => 'passed',
            'verification_results' => ['required_outputs' => true],
            'started_at' => now()->subSecond(),
            'completed_at' => now(),
        ]);
        $run->stepRuns()->create([
            'automation_workflow_version_step_id' => $steps[1]->id,
            'sequence' => 1,
            'status' => 'pending',
            'resolved_inputs' => null,
            'outputs' => null,
        ]);

        $loaded = AutomationRun::query()
            ->with(['workflow', 'version', 'virtualMachine', 'starter', 'stepRuns.versionStep', 'stepRuns.provisioningJob', 'stepRuns.requestSnapshot'])
            ->findOrFail($run->id);

        $this->assertSame($workflow->id, $loaded->workflow->id);
        $this->assertSame($version->id, $loaded->version->id);
        $this->assertSame($vm->id, $loaded->virtualMachine->id);
        $this->assertSame($user->id, $loaded->starter->id);
        $this->assertSame(['service_name' => 'apache2'], $loaded->workflow_inputs);
        $this->assertSame(['package_manager' => 'apt'], $loaded->stepRuns[0]->outputs);
        $this->assertSame($job->id, $loaded->stepRuns[0]->provisioningJob->id);
        $this->assertSame($snapshot->id, $loaded->stepRuns[0]->requestSnapshot->id);
        $this->assertSame('gather_facts', $first->versionStep->step_key);
        $this->assertSame(['succeeded', 'pending'], $loaded->stepRuns->pluck('status')->all());
    }

    public function test_published_workflow_versions_and_their_steps_are_immutable(): void
    {
        [$user, $blueprints] = $this->blueprintVersions();
        [, $version] = $this->publishedWorkflow($user, $blueprints);

        try {
            $version->steps->first()->update(['name' => 'Changed after publication']);
            $this->fail('A published Workflow step should be immutable.');
        } catch (LogicException $exception) {
            $this->assertSame('Steps in a published Automation Workflow version are immutable.', $exception->getMessage());
        }

        try {
            $version->update(['input_schema' => ['type' => 'object', 'properties' => []]]);
            $this->fail('A published Workflow version should be immutable.');
        } catch (LogicException $exception) {
            $this->assertSame('Published Automation Workflow versions are immutable.', $exception->getMessage());
        }

        $version->refresh()->update(['status' => AutomationWorkflowVersion::DEPRECATED]);
        $this->assertSame(AutomationWorkflowVersion::DEPRECATED, $version->fresh()->status);
    }

    /** @return array{User, Collection<int, BlueprintVersion>} */
    private function blueprintVersions(): array
    {
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $definitions = [
            [
                'name' => 'gather-linux-facts',
                'label' => 'Gather Linux facts',
                'schema' => $this->closedSchema([]),
                'output_schema' => $this->closedSchema([
                    'package_manager' => ['type' => 'string'],
                ], ['package_manager']),
            ],
            [
                'name' => 'install-web-service',
                'label' => 'Install web service',
                'schema' => $this->closedSchema([
                    'service_name' => ['type' => 'string'],
                    'package_manager' => ['type' => 'string'],
                ], ['service_name', 'package_manager']),
                'output_schema' => $this->closedSchema([
                    'service_state' => ['type' => 'string'],
                ], ['service_state']),
            ],
        ];
        $versions = collect();
        foreach ($definitions as $definition) {
            $blueprint = Blueprint::create([
                'name' => $definition['name'],
                'label' => $definition['label'],
                'category' => 'Workflow Components',
                'version' => '1.0.0',
                'status' => 'published',
                'provider' => 'mock',
                'schema' => $definition['schema'],
                'output_schema' => $definition['output_schema'],
                'workflow_definition' => $this->blueprintWorkflow(),
            ]);
            $versions->push($blueprint->versions()->create([
                'version' => '1.0.0',
                'status' => 'published',
                'schema' => $definition['schema'],
                'output_schema' => $definition['output_schema'],
                'workflow_definition' => $this->blueprintWorkflow(),
                'workflow_checksum' => hash('sha256', json_encode($this->blueprintWorkflow(), JSON_UNESCAPED_SLASHES)),
                'created_by' => $user->id,
                'published_at' => now(),
            ]));
        }

        return [$user, $versions];
    }

    /** @return array{AutomationWorkflow, AutomationWorkflowVersion} */
    private function publishedWorkflow(User $user, $blueprints): array
    {
        $workflow = AutomationWorkflow::create([
            'name' => 'web-service-run-'.strtolower((string) str()->ulid()),
            'label' => 'Web service run',
            'version' => 1,
            'status' => 'published',
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        $version = $workflow->versions()->create([
            'version' => 1,
            'status' => AutomationWorkflowVersion::DRAFT,
            'input_schema' => $this->inputSchema(),
            'definition_checksum' => str_repeat('a', 64),
            'created_by' => $user->id,
        ]);
        $version->steps()->createMany([
            [
                'blueprint_version_id' => $blueprints[0]->id,
                'step_key' => 'gather_facts',
                'name' => 'Gather facts',
                'sequence' => 0,
                'input_mapping' => [],
            ],
            [
                'blueprint_version_id' => $blueprints[1]->id,
                'step_key' => 'install_service',
                'name' => 'Install service',
                'sequence' => 1,
                'input_mapping' => [
                    'service_name' => '{{ workflow.inputs.service_name }}',
                    'package_manager' => '{{ steps.gather_facts.outputs.package_manager }}',
                ],
            ],
        ]);
        $version = app(AutomationWorkflowPublicationService::class)->publish($version, $user);

        return [$workflow->fresh(), $version];
    }

    private function virtualMachine(User $user): VirtualMachine
    {
        $account = CloudAccount::create([
            'name' => 'Automation run simulator',
            'provider' => 'mock',
            'enabled' => true,
            'credentials' => [],
            'created_by' => $user->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Automation run targets',
            'slug' => 'automation-run-targets',
            'owner_user_id' => $user->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-automation-run',
        ]);

        return VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $user->id,
            'name' => 'automation-target-01',
            'provider' => 'mock',
            'status' => 'running',
            'external_id' => 'mock/automation-target-01',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-automation-run',
            'size' => 'sim-medium',
            'image' => 'mock:image:test:1',
            'os_disk_gb' => 32,
            'private_ip' => '192.0.2.40',
        ]);
    }

    private function inputSchema(): array
    {
        return $this->closedSchema([
            'service_name' => ['type' => 'string'],
        ], ['service_name']);
    }

    private function closedSchema(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    private function blueprintWorkflow(): array
    {
        return [
            'version' => 1,
            'steps' => [[
                'key' => 'execute_component',
                'name' => 'Execute component',
                'type' => 'ansible',
                'depends_on' => [],
                'timeout_seconds' => 60,
                'retries' => 0,
                'on_failure' => 'fail',
                'config' => [
                    'playbook' => "---\n- hosts: all\n  tasks:\n    - ansible.builtin.debug:\n        msg: complete\n",
                ],
            ]],
        ];
    }
}
