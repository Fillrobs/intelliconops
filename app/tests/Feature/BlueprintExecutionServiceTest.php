<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Models\AutomationKnowledgeSource;
use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\CloudAccount;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\BlueprintExecutionService;
use App\Services\BlueprintWorkflowValidator;
use App\Services\CloudWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BlueprintExecutionServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_queues_an_exact_published_version_idempotently_and_persists_validated_outputs(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture();

        [$job, $created] = app(BlueprintExecutionService::class)->queue(
            $version,
            $vm,
            ['service_name' => 'nginx'],
            $admin,
        );
        [$duplicate, $duplicateCreated] = app(BlueprintExecutionService::class)->queue(
            $version,
            $vm,
            ['service_name' => 'nginx'],
            $admin,
        );

        $this->assertTrue($created);
        $this->assertFalse($duplicateCreated);
        $this->assertSame($job->id, $duplicate->id);
        $this->assertSame(BlueprintExecutionService::ACTION, $job->action);
        $this->assertSame(JobStatus::Queued, $job->status);
        $this->assertSame($version->id, $job->request['blueprint_version_id']);
        $this->assertSame($version->workflow_checksum, $job->request['workflow_checksum']);
        $this->assertArrayNotHasKey('blueprint_inputs', $job->request);
        $this->assertSame($version->version, $job->requestSnapshot->blueprint_version);
        $this->assertEquals($version->workflow_definition, $job->requestSnapshot->workflow_definition);
        $this->assertEquals($version->output_schema, $job->requestSnapshot->output_schema);
        $this->assertSame(['service_name' => 'nginx'], $job->requestSnapshot->request_params['blueprint_inputs']);
        $this->assertSame($version->id, $job->requestSnapshot->effective_policy['blueprint_version_id']);
        $this->assertDatabaseCount('request_snapshots', 1);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'blueprint.execution_requested',
            'auditable_id' => $job->id,
        ]);
        Queue::assertPushed(ManageVirtualMachine::class, 1);

        Http::fake([
            '*/v1/automation/execute' => Http::response([
                'ok' => true,
                'changed' => true,
                'output' => 'configured',
                'declared_outputs' => ['service_name' => 'nginx'],
            ]),
        ]);

        app(CloudWorker::class)->execute($job);

        $this->assertSame(JobStatus::Succeeded, $job->fresh()->status);
        $this->assertSame('running', $vm->fresh()->status);
        $this->assertSame(['service_name' => 'nginx'], $job->fresh()->result['blueprint_outputs']);
        $this->assertSame(
            ['service_name' => 'nginx'],
            $job->fresh()->workflowRun->context['blueprint_outputs'],
        );
        $this->assertSame('passed', $job->fresh()->workflowRun->context['output_validation']['status']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/jobs/execute'));
    }

    public function test_it_honours_blueprint_approval_policy_for_a_vm_manager_without_approval_rights(): void
    {
        Queue::fake();
        $managerRole = Role::create([
            'name' => 'workflow_manager',
            'label' => 'Workflow manager',
            'permissions' => ['virtual_machines.manage', 'jobs.view'],
        ]);
        $manager = User::factory()->create(['role_id' => $managerRole->id]);
        [, $version, $vm] = $this->fixture(requiresApproval: true);
        $vm->group->members()->attach($manager, ['role' => GroupRole::Member->value]);
        $vm->update(['owner_user_id' => $manager->id]);

        [$job, $created] = app(BlueprintExecutionService::class)->queue($version, $vm->fresh(), [], $manager);

        $this->assertTrue($created);
        $this->assertSame(JobStatus::PendingApproval, $job->status);
        $this->assertNull($job->approved_by);
        $this->assertSame('yes', $job->requestSnapshot->approval_required);
        $this->assertTrue($job->requestSnapshot->effective_policy['requires_approval']);
        Queue::assertNothingPushed();
    }

    public function test_it_rejects_inputs_that_do_not_satisfy_the_published_contract(): void
    {
        [$admin, $version, $vm] = $this->fixture();

        try {
            app(BlueprintExecutionService::class)->queue(
                $version,
                $vm,
                ['service_name' => 42, 'undeclared' => true],
                $admin,
            );
            $this->fail('Invalid Blueprint inputs should have been rejected.');
        } catch (ValidationException $exception) {
            $messages = implode(' ', $exception->errors()['blueprint_inputs']);
            $this->assertStringContainsString('undeclared fields: undeclared', $messages);
        }

        $this->assertDatabaseCount('provisioning_jobs', 0);
    }

    public function test_it_does_not_mistake_a_different_in_flight_execution_for_an_idempotent_retry(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture();
        app(BlueprintExecutionService::class)->queue($version, $vm, ['service_name' => 'nginx'], $admin);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('A different Blueprint execution is already in progress for this VM.');

        app(BlueprintExecutionService::class)->queue($version, $vm, ['service_name' => 'apache2'], $admin);
    }

    public function test_mandatory_policy_is_rechecked_before_a_blueprint_execution_is_queued(): void
    {
        [$admin, $version, $vm] = $this->fixture();
        $policyGroup = RbacGroup::create([
            'name' => 'Execution policy scope',
            'slug' => 'execution-policy-scope-'.str()->random(6),
            'role_id' => $admin->role_id,
            'is_active' => true,
        ]);
        $policyGroup->vmGroups()->attach($vm->vm_group_id);
        $content = 'Every applicable virtual machine workflow must implement the Ubuntu auditd contract.';
        AutomationKnowledgeSource::create([
            'title' => 'Execution auditd policy',
            'slug' => 'execution-auditd-policy-'.str()->random(6),
            'category' => 'Security policy',
            'source_type' => 'security_policy',
            'rbac_group_id' => $policyGroup->id,
            'provider' => 'mock',
            'resource_type' => 'virtual_machine',
            'data_classification' => 'approved_internal',
            'policy_authority' => 'mandatory',
            'validator_key' => 'ubuntu_auditd_v1',
            'tags' => ['auditd'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);

        try {
            app(BlueprintExecutionService::class)->queue($version, $vm, ['service_name' => 'nginx'], $admin);
            $this->fail('A non-compliant workflow must not be queued.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('failed mandatory policy', $exception->errors()['knowledge_policy'][0]);
        }

        $this->assertDatabaseCount('provisioning_jobs', 0);
        $this->assertDatabaseCount('request_snapshots', 0);
    }

    /** @return array{User, BlueprintVersion, VirtualMachine} */
    private function fixture(bool $requiresApproval = false): array
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $workflow = [
            'version' => 1,
            'steps' => [[
                'key' => 'configure_service',
                'name' => 'Configure service',
                'type' => 'ansible',
                'depends_on' => [],
                'timeout_seconds' => 60,
                'retries' => 0,
                'on_failure' => 'fail',
                'config' => [
                    'playbook' => <<<'YAML'
---
- name: Configure service
  hosts: all
  tasks:
    - name: Publish declared output
      ansible.builtin.set_fact:
        intellicon_outputs:
          service_name: "{{ service_name }}"
YAML,
                    'variables' => ['service_name' => '{{ inputs.service_name }}'],
                ],
            ]],
        ];
        $workflow = app(BlueprintWorkflowValidator::class)->validate($workflow);
        $inputSchema = [
            'type' => 'object',
            'properties' => [
                'service_name' => ['type' => 'string', 'minLength' => 1],
            ],
            'required' => ['service_name'],
            'additionalProperties' => false,
        ];
        $outputSchema = [
            'type' => 'object',
            'properties' => [
                'service_name' => ['type' => 'string'],
            ],
            'required' => ['service_name'],
            'additionalProperties' => false,
        ];
        $blueprint = Blueprint::create([
            'name' => 'workflow-service-'.strtolower((string) str()->ulid()),
            'label' => 'Workflow service',
            'category' => 'Applications',
            'version' => '1.0.0',
            'status' => 'published',
            'provider' => 'mock',
            'schema' => $inputSchema,
            'output_schema' => $outputSchema,
            'defaults' => ['service_name' => 'nginx'],
            'workflow_definition' => $workflow,
            'requires_approval' => $requiresApproval,
        ]);
        $version = $blueprint->versions()->create([
            'version' => '1.0.0',
            'status' => 'published',
            'schema' => $inputSchema,
            'output_schema' => $outputSchema,
            'defaults' => ['service_name' => 'nginx'],
            'workflow_definition' => $workflow,
            'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($workflow),
            'published_at' => now(),
            'created_by' => $admin->id,
        ]);
        $account = CloudAccount::create([
            'name' => 'Workflow simulator '.str()->ulid(),
            'provider' => 'mock',
            'enabled' => true,
            'credentials' => [],
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Workflow targets '.str()->ulid(),
            'slug' => 'workflow-targets-'.strtolower((string) str()->ulid()),
            'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-workflow-targets',
        ]);
        $group->members()->attach($admin, ['role' => GroupRole::Owner->value]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $admin->id,
            'name' => 'workflow-target-'.strtolower((string) str()->ulid()),
            'provider' => 'mock',
            'status' => 'running',
            'external_id' => 'mock/workflow-target',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-workflow-targets',
            'size' => 'sim-medium',
            'image' => 'mock:image:test:1',
            'os_disk_gb' => 32,
            'private_ip' => '192.0.2.30',
        ]);

        return [$admin, $version, $vm];
    }
}
