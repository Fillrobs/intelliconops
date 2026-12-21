<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Jobs\ProvisionAutomationRunTargets;
use App\Models\AutomationRun;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\CloudAccount;
use App\Models\IacDeployment;
use App\Models\IacRun;
use App\Models\ProvisioningJob;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\AutomationTargetSetProvisioner;
use App\Services\AutomationWorkflowPublicationService;
use App\Services\AutomationWorkflowRunner;
use App\Services\AutomationWorkflowRunService;
use App\Services\BlueprintWorkflowValidator;
use App\Services\IacDeploymentManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AutomationWorkflowProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_records_provisioning_specs_and_gates_the_role_steps(): void
    {
        [$admin, $version, $vm, $account] = $this->fixture();
        $spec = $this->spec($account);

        $run = app(AutomationWorkflowRunService::class)->start(
            $version,
            $vm,
            ['service_name' => 'apache2'],
            $admin,
            ['web' => ['provision' => $spec]],
        );

        $this->assertSame(AutomationRun::QUEUED, $run->status);
        $this->assertSame([], $run->target_set['web']);
        $this->assertSame(2, $run->provisioning_specs['web']['count']);
        $this->assertSame('azure/linux_vm', $run->provisioning_specs['web']['module_key']);
        $this->assertSame(2, $run->context['provisioning']['specs']['web']['count']);
        $this->assertTrue($run->context['steps']['probe_nodes']['target']['provisioned']);
        $this->assertSame([], $run->context['steps']['probe_nodes']['target']['virtual_machines']);

        $stepRun = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $this->assertNull($stepRun->node_vm_id);
        $this->assertNull($stepRun->provisioning_job_id);
    }

    public function test_start_rejects_invalid_provisioning_specs(): void
    {
        [$admin, $version, $vm, $account] = $this->fixture();
        $runs = app(AutomationWorkflowRunService::class);
        $reject = function (array $spec) use ($runs, $version, $vm, $admin) {
            try {
                $runs->start($version, $vm, ['service_name' => 'apache2'], $admin, ['web' => ['provision' => $spec]]);
                $this->fail('Expected the provisioning spec to be rejected.');
            } catch (ValidationException $exception) {
                return $this->messages($exception);
            }
        };

        $spec = $this->spec($account);
        $spec['count'] = 0;
        $this->assertStringContainsString('count must be an integer between 1 and 50', $reject($spec));

        $spec = $this->spec($account);
        $spec['module_key'] = 'unknown/linux_vm';
        $this->assertStringContainsString("unindexed module 'unknown/linux_vm'", $reject($spec));

        $spec = $this->spec($account);
        $spec['module_key'] = 'aws/linux_vm';
        $this->assertStringContainsString("does not match the account provider 'azure'", $reject($spec));

        $spec = $this->spec($account);
        unset($spec['inputs']['size']);
        $this->assertStringContainsString("missing the required module input 'size'", $reject($spec));

        $disabled = CloudAccount::create([
            'name' => 'Disabled azure account',
            'provider' => 'azure',
            'enabled' => false,
            'credentials' => [],
            'created_by' => $admin->id,
        ]);
        $spec = $this->spec($disabled);
        $this->assertStringContainsString('missing or disabled cloud account', $reject($spec));
    }

    public function test_runner_dispatches_the_provisioning_job_once_and_holds_the_steps(): void
    {
        Queue::fake();
        [$admin, $version, $vm, $account] = $this->fixture();
        $runner = app(AutomationWorkflowRunner::class);

        $run = $runner->start(
            $version,
            $vm,
            ['service_name' => 'apache2'],
            $admin,
            ['web' => ['provision' => $this->spec($account)]],
        );

        Queue::assertPushed(ProvisionAutomationRunTargets::class, 1);
        Queue::assertPushed(
            ProvisionAutomationRunTargets::class,
            fn (ProvisionAutomationRunTargets $job) => $job->automationRunId === $run->id,
        );
        $this->assertSame(0, ProvisioningJob::count());
        $this->assertNull($run->fresh()->stepRuns()->where('sequence', 0)->firstOrFail()->provisioning_job_id);
        $this->assertNotNull($run->fresh()->context['provisioning']['job_dispatched_at']);

        // Re-entry does not dispatch a second provisioning job.
        app(AutomationWorkflowRunner::class)->advance($run->fresh());
        Queue::assertPushed(ProvisionAutomationRunTargets::class, 1);
    }

    public function test_provisioning_binds_new_vms_into_the_target_set_and_advances_the_fan_out(): void
    {
        Queue::fake();
        [$admin, $version, $vm, $account] = $this->fixture();

        $this->mockIacManager($admin, $vm);

        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start(
            $version,
            $vm,
            ['service_name' => 'apache2'],
            $admin,
            ['web' => ['provision' => $this->spec($account)]],
        );

        $this->assertTrue(app(AutomationTargetSetProvisioner::class)->needsProvisioning($run->fresh()));

        $run = app(AutomationTargetSetProvisioner::class)->provision($run->fresh());

        $this->assertNull($run->provisioning_specs);
        $this->assertCount(2, $run->target_set['web']);
        $this->assertSame(2, VirtualMachine::whereNotNull('iac_deployment_id')->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.targets_provisioned',
            'auditable_id' => $run->id,
        ]);

        $run = $runner->advance($run->fresh());
        $parent = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $children = $parent->childStepRuns()->orderBy('sequence_in_fanout')->get();

        $this->assertCount(2, $children);
        $this->assertSame($run->target_set['web'], $children->pluck('node_vm_id')->all());
        foreach ($children as $child) {
            $this->assertNotNull($child->provisioning_job_id);
            $this->assertSame($child->node_vm_id, $child->provisioningJob->virtual_machine_id);
        }
    }

    public function test_run_page_renders_the_provisioning_option_for_a_role(): void
    {
        $account = $this->azureAccount();
        [$admin, $version, $vm] = $this->fixture([
            'web' => ['count' => 2, 'provision' => $this->spec($account)],
        ]);

        $this->actingAs($admin)
            ->get(route('workflows.show', $version->workflow))
            ->assertOk()
            ->assertSee('Provision 2 new')
            ->assertSee('azure/linux_vm')
            ->assertSee('Standard_D2as_v4');
    }

    public function test_store_accepts_a_form_submitted_provisioning_spec(): void
    {
        Queue::fake();
        $account = $this->azureAccount();
        [$admin, $version, $vm] = $this->fixture([
            'web' => ['count' => 2, 'provision' => $this->spec($account)],
        ]);

        // The form submits scalar values as strings; the provisioner must coerce them.
        $response = $this->actingAs($admin)->post(route('workflows.runs.store', $version->workflow), [
            'virtual_machine_id' => $vm->id,
            'workflow_inputs' => ['service_name' => 'apache2'],
            'target_set' => [
                'web' => ['provision' => [
                    'count' => '2',
                    'module_key' => 'azure/linux_vm',
                    'module_version' => '1.0.0',
                    'cloud_account_id' => (string) $account->id,
                    'inputs' => [
                        'region' => 'uksouth',
                        'resource_group_name' => 'rg-provisioning-test',
                        'size' => 'Standard_D2as_v4',
                        'image' => 'ubuntu-24.04',
                        'subnet_id' => '/subscriptions/x/resourceGroups/y/providers/Microsoft.Network/virtualNetworks/z/subnets/default',
                        'ssh_key_reference' => 'platform-automation',
                    ],
                ]],
            ],
        ]);

        $run = AutomationRun::query()->sole();
        $response->assertRedirect(route('workflows.runs.show', $run));

        $this->assertSame(2, $run->provisioning_specs['web']['count']);
        $this->assertSame($account->id, $run->provisioning_specs['web']['cloud_account_id']);
        $this->assertSame([], $run->target_set['web']);
        Queue::assertPushed(ProvisionAutomationRunTargets::class, 1);
    }

    public function test_run_page_shows_fan_out_nodes(): void
    {
        Queue::fake();
        [$admin, $version, $vm, $account] = $this->fixture();
        $this->mockIacManager($admin, $vm);

        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin, ['web' => ['provision' => $this->spec($account)]]);
        $run = app(AutomationTargetSetProvisioner::class)->provision($run->fresh());
        $run = $runner->advance($run->fresh());

        $this->actingAs($admin)
            ->get(route('workflows.runs.show', $run))
            ->assertOk()
            ->assertSee('Fan-out across 2 nodes')
            ->assertSee('provisioned-');
    }

    private function azureAccount(): CloudAccount
    {
        return CloudAccount::create([
            'name' => 'Azure form account '.strtolower((string) str()->ulid()),
            'provider' => 'azure',
            'enabled' => true,
            'credentials' => [],
            'created_by' => User::factory()->create([
                'role_id' => Role::where('name', 'administrator')->value('id'),
            ])->id,
        ]);
    }

    private function mockIacManager(User $admin, VirtualMachine $vm): void
    {
        $deploymentId = null;
        $node = 0;

        $this->mock(IacDeploymentManager::class, function ($mock) use ($admin, $vm, &$deploymentId, &$node) {
            $mock->shouldReceive('create')->andReturnUsing(function (User $user, array $data) use (&$deploymentId) {
                $deployment = IacDeployment::create([
                    'cloud_account_id' => $data['cloud_account_id'],
                    'automation_run_id' => $data['automation_run_id'] ?? null,
                    'name' => $data['name'],
                    'description' => $data['description'],
                    'module_key' => $data['module_key'],
                    'module_version' => $data['module_version'],
                    'inputs' => $data['inputs'],
                    'execution_engine' => 'opentofu',
                    'cloud_provider' => 'azure',
                    'state_backend_type' => 'local',
                    'status' => 'draft',
                    'working_directory_key' => (string) str()->uuid(),
                    'configuration_hash' => str_repeat('a', 64),
                    'created_by' => $user->id,
                ]);
                $deploymentId = $deployment->id;

                return $deployment;
            });
            $mock->shouldReceive('validate')->andReturn(['ok' => true]);
            $mock->shouldReceive('plan')->andReturnUsing(function () use ($admin, &$deploymentId) {
                $run = IacRun::create([
                    'iac_deployment_id' => $deploymentId,
                    'operation' => 'plan',
                    'status' => 'succeeded',
                    'started_by' => $admin->id,
                    'configuration_hash' => str_repeat('a', 64),
                    'plan_hash' => str_repeat('b', 64),
                    'approval_status' => 'awaiting_approval',
                ]);

                return ['ok' => true, 'run' => $run];
            });
            $mock->shouldReceive('approve')->andReturnUsing(function () use ($admin, &$deploymentId) {
                $run = IacRun::create([
                    'iac_deployment_id' => $deploymentId,
                    'operation' => 'apply',
                    'status' => 'queued',
                    'started_by' => $admin->id,
                    'configuration_hash' => str_repeat('a', 64),
                    'plan_hash' => str_repeat('b', 64),
                ]);

                return ['ok' => true, 'run' => $run];
            });
            $mock->shouldReceive('applyQueued')->andReturnUsing(function (IacRun $applyRun) use ($admin, $vm, &$deploymentId, &$node) {
                $node++;
                VirtualMachine::create([
                    'vm_group_id' => $vm->group->id,
                    'cloud_account_id' => $vm->cloud_account_id,
                    'iac_deployment_id' => $deploymentId,
                    'owner_user_id' => $admin->id,
                    'name' => "provisioned-{$deploymentId}",
                    'provider' => 'mock',
                    'status' => 'running',
                    'external_id' => 'mock/provisioned-'.$node,
                    'region' => 'uksouth',
                    'resource_group_name' => 'rg-workflow-runtime',
                    'size' => 'sim-medium',
                    'image' => 'mock:image:test:1',
                    'os_disk_gb' => 32,
                    'private_ip' => '192.0.2.'.(60 + $node),
                ]);

                return ['ok' => true, 'run' => $applyRun];
            });
        });
    }

    /** @return array{User, AutomationWorkflowVersion, VirtualMachine, CloudAccount} */
    private function fixture(?array $targetRoles = null): array
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $probe = $this->blueprintVersion(
            'prov-probe-nodes',
            $this->schema(['service_name' => ['type' => 'string']], ['service_name']),
            [],
            $this->schema(['node_id' => ['type' => 'string']], ['node_id']),
            $admin,
        );
        $workflow = AutomationWorkflow::create([
            'name' => 'prov-workflow-'.strtolower((string) str()->ulid()),
            'label' => 'Provisioning workflow',
            'version' => 1,
            'status' => 'draft',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        $version = $workflow->versions()->create([
            'version' => 1,
            'status' => AutomationWorkflowVersion::DRAFT,
            'input_schema' => $this->schema(['service_name' => ['type' => 'string']], ['service_name']),
            'target_roles' => $targetRoles,
            'definition_checksum' => str_repeat('0', 64),
            'created_by' => $admin->id,
        ]);
        $version->steps()->create([
            'blueprint_version_id' => $probe->id,
            'step_key' => 'probe_nodes',
            'name' => 'Probe nodes',
            'sequence' => 0,
            'target_role' => 'web',
            'fan_out' => true,
            'input_mapping' => ['service_name' => '{{ workflow.inputs.service_name }}'],
        ]);
        $version = app(AutomationWorkflowPublicationService::class)->publish($version, $admin);

        $account = CloudAccount::create([
            'name' => 'Azure provisioning test',
            'provider' => 'azure',
            'enabled' => true,
            'credentials' => [],
            'created_by' => $admin->id,
        ]);

        return [$admin, $version, $this->environment($admin), $account];
    }

    private function spec(CloudAccount $account): array
    {
        return [
            'count' => 2,
            'module_key' => 'azure/linux_vm',
            'module_version' => '1.0.0',
            'cloud_account_id' => $account->id,
            'inputs' => [
                'region' => 'uksouth',
                'resource_group_name' => 'rg-provisioning-test',
                'size' => 'Standard_D2as_v4',
                'image' => 'ubuntu-24.04',
                'subnet_id' => '/subscriptions/x/resourceGroups/y/providers/Microsoft.Network/virtualNetworks/z/subnets/default',
                'ssh_key_reference' => 'platform-automation',
            ],
        ];
    }

    private function environment(User $admin): VirtualMachine
    {
        $account = CloudAccount::create([
            'name' => 'Workflow runtime simulator',
            'provider' => 'mock',
            'enabled' => true,
            'credentials' => [],
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Workflow runtime targets',
            'slug' => 'prov-runtime-targets-'.strtolower((string) str()->ulid()),
            'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-workflow-runtime',
        ]);
        $group->members()->attach($admin, ['role' => GroupRole::Owner->value]);

        return VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $admin->id,
            'name' => 'workflow-runtime-01',
            'provider' => 'mock',
            'status' => 'running',
            'external_id' => 'mock/workflow-runtime-01',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-workflow-runtime',
            'size' => 'sim-medium',
            'image' => 'mock:image:test:1',
            'os_disk_gb' => 32,
            'private_ip' => '192.0.2.50',
        ]);
    }

    private function blueprintVersion(
        string $name,
        array $inputSchema,
        array $defaults,
        array $outputSchema,
        User $user,
    ): BlueprintVersion {
        $workflow = [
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
        $workflow = app(BlueprintWorkflowValidator::class)->validate($workflow);
        $blueprint = Blueprint::create([
            'name' => $name,
            'label' => str($name)->headline(),
            'category' => 'Workflow Components',
            'version' => '1.0.0',
            'status' => 'published',
            'provider' => 'mock',
            'schema' => $inputSchema,
            'defaults' => $defaults,
            'output_schema' => $outputSchema,
            'workflow_definition' => $workflow,
        ]);

        return $blueprint->versions()->create([
            'version' => '1.0.0',
            'status' => 'published',
            'schema' => $inputSchema,
            'defaults' => $defaults,
            'output_schema' => $outputSchema,
            'workflow_definition' => $workflow,
            'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($workflow),
            'created_by' => $user->id,
            'published_at' => now(),
        ]);
    }

    private function schema(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    private function messages(ValidationException $exception): string
    {
        return implode(' ', $exception->errors()['automation_workflow_run']);
    }
}
