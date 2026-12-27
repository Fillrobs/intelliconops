<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Jobs\ApplyIacPlan;
use App\Jobs\PrepareBlueprintIacPlan;
use App\Jobs\ProvisionVirtualMachine;
use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\RequestSnapshot;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Models\WorkflowRun;
use App\Services\BlueprintDraftAssistant;
use App\Services\BlueprintWorkflowValidator;
use App\Services\CloudWorker;
use App\Services\IacBlueprintBindingContext;
use App\Services\IacDeploymentManager;
use App\Services\WorkflowDraftAssistant;
use App\Services\WorkflowTemplateResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ExecutableBlueprintWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_retry_of_failed_opentofu_step_queues_a_new_plan(): void
    {
        Queue::fake();
        $admin = $this->user('administrator');
        $account = CloudAccount::create([
            'name' => 'AWS retry', 'provider' => 'aws', 'enabled' => true,
            'credentials' => [], 'settings' => [], 'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Retry group', 'slug' => 'retry-group', 'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id, 'region' => 'eu-west-2', 'resource_group_name' => 'subnet-12345678',
        ]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id, 'cloud_account_id' => $account->id, 'owner_user_id' => $admin->id,
            'name' => 'retry-vm', 'provider' => 'aws', 'status' => 'requested', 'region' => 'eu-west-2',
            'resource_group_name' => 'subnet-12345678', 'size' => 't3.micro', 'image' => 'ubuntu-24.04',
            'os_disk_gb' => 20, 'network' => ['subnet_id' => 'subnet-12345678'], 'metadata' => [],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id, 'requested_by' => $admin->id, 'action' => 'create',
            'status' => JobStatus::Queued,
        ]);
        $run = WorkflowRun::create([
            'provisioning_job_id' => $job->id, 'virtual_machine_id' => $vm->id,
            'action' => 'create', 'status' => 'failed',
        ]);
        $step = $run->addStep('OpenTofu', 'provision', 0, null, [
            'step_key' => 'provision_vm', 'step_type' => 'opentofu',
        ]);
        $step->fail('IAC_PLAN_FAILED');

        app(CloudWorker::class)->execute($job->fresh());

        $this->assertSame('planning', $run->fresh()->status);
        $this->assertSame('running', $step->fresh()->status);
        Queue::assertPushed(PrepareBlueprintIacPlan::class, fn ($queued) => $queued->workflowStepId === $step->id);
        Queue::assertNotPushed(ApplyIacPlan::class);
    }

    public function test_published_opentofu_nginx_blueprint_uses_the_governed_workflow_contract(): void
    {
        $blueprint = Blueprint::where('name', 'azure-opentofu-nginx')->firstOrFail();
        $workflow = app(BlueprintWorkflowValidator::class)->validate($blueprint->workflow_definition);

        $this->assertSame('published', $blueprint->status);
        $this->assertTrue($blueprint->requires_approval);
        $this->assertSame('opentofu', $workflow['steps'][0]['type']);
        $this->assertSame('azure/linux_vm', $workflow['steps'][0]['config']['module_key']);
        $this->assertSame(
            '{{ steps.create_vm.outputs.private_ip }}',
            $workflow['steps'][2]['config']['variables']['deployment_private_ip'],
        );
        $this->assertSame(
            $blueprint->workflow_definition,
            $blueprint->versions()->where('version', '1.0.0')->firstOrFail()->workflow_definition,
        );
    }

    public function test_administrator_can_generate_review_save_and_publish_an_immutable_workflow(): void
    {
        Http::fake([
            '*/v1/automation/validate' => Http::response([
                'ok' => true,
                'checks' => [
                    ['key' => 'wait_for_guest', 'status' => 'pass', 'message' => 'Configuration accepted.'],
                    ['key' => 'configure_web_server', 'status' => 'pass', 'message' => 'Syntax valid.'],
                    ['key' => 'verify_web_service', 'status' => 'pass', 'message' => 'Configuration accepted.'],
                ],
            ]),
        ]);
        $admin = $this->user('administrator');
        $viewer = $this->user('vm_viewer');
        $blueprint = $this->blueprint();
        $oldChecksum = $blueprint->versions()->firstOrFail()->workflow_checksum;

        $this->actingAs($viewer)->postJson(route('blueprints.workflow.draft', $blueprint), [
            'prompt' => 'Configure an Nginx web server after provisioning.',
        ])->assertForbidden();

        $this->actingAs($admin)->post(route('blueprints.draft', $blueprint), [
            'expected_version' => '1.0.0',
            'confirm_version_migration' => '1',
        ])
            ->assertRedirect();
        $this->assertSame('draft', $blueprint->fresh()->status);

        $generated = $this->actingAs($admin)->postJson(route('blueprints.workflow.draft', $blueprint), [
            'prompt' => 'Configure an Nginx web server after provisioning and verify HTTP.',
        ])->assertOk()->json('workflow_definition');

        $this->actingAs($admin)->put(route('blueprints.workflow.update', $blueprint), [
            'workflow_definition' => json_encode($generated),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('blueprints.studio.validate', $blueprint))->assertRedirect();
        $blueprint->refresh();
        $this->actingAs($admin)->postJson(route('blueprints.reviews.store', $blueprint), [
            'revision' => $blueprint->revision,
            'bundle_checksum' => $blueprint->bundle_checksum,
            'comment' => 'Add executable web-server configuration.',
        ])->assertCreated();
        $review = $blueprint->changeReviews()->firstOrFail();
        $reviewer = User::factory()->create(['role_id' => $admin->role_id]);
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), [
            'bundle_checksum' => $review->bundle_checksum,
        ])->assertOk();

        $published = $blueprint->fresh()->versions()->where('version', '1.0.1')->firstOrFail();
        $this->assertSame('published', $published->status);
        $this->assertEquals($generated, $published->workflow_definition);
        $this->assertNotNull($published->workflow_checksum);
        $this->assertSame($oldChecksum, $blueprint->versions()->where('version', '1.0.0')->value('workflow_checksum'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'blueprint.workflow_draft_generated', 'auditable_id' => $blueprint->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'blueprint.workflow_updated', 'auditable_id' => $blueprint->id]);
    }

    public function test_workflow_validator_rejects_embedded_credentials_and_local_execution(): void
    {
        $definition = app(WorkflowDraftAssistant::class)->generate('Configure an Nginx web server.');
        $definition['steps'][1]['config']['playbook'] .= "\n  connection: local\n  vars:\n    ansible_password: unsafe\n";

        try {
            app(BlueprintWorkflowValidator::class)->validate($definition);
            $this->fail('Unsafe workflow should have been rejected.');
        } catch (ValidationException $exception) {
            $messages = $exception->errors()['workflow_definition'];
            $this->assertStringContainsString('connection: local', implode(' ', $messages));
            $this->assertStringContainsString('ansible_password:', implode(' ', $messages));
        }
    }

    public function test_workflow_checksum_is_stable_when_json_object_keys_are_reordered(): void
    {
        $validator = app(BlueprintWorkflowValidator::class);
        $first = [
            'version' => 1,
            'steps' => [[
                'key' => 'gather_facts',
                'name' => 'Gather facts',
                'type' => 'ansible',
                'config' => [
                    'playbook' => "---\n- hosts: all\n  tasks: []\n",
                    'variables' => ['alpha' => 1, 'beta' => 2],
                ],
            ]],
        ];
        $jsonbOrdered = [
            'steps' => [[
                'type' => 'ansible',
                'name' => 'Gather facts',
                'key' => 'gather_facts',
                'config' => [
                    'variables' => ['beta' => 2, 'alpha' => 1],
                    'playbook' => "---\n- hosts: all\n  tasks: []\n",
                ],
            ]],
            'version' => 1,
        ];

        $this->assertSame($validator->checksum($first), $validator->checksum($jsonbOrdered));
    }

    public function test_blueprint_cannot_publish_when_worker_syntax_check_fails(): void
    {
        Http::fake([
            '*/v1/automation/validate' => Http::response([
                'ok' => false,
                'checks' => [['key' => 'configure_web_server', 'status' => 'fail', 'message' => 'Invalid YAML.']],
            ]),
        ]);
        $admin = $this->user('administrator');
        $blueprint = $this->blueprint();
        $this->actingAs($admin)->post(route('blueprints.draft', $blueprint), [
            'expected_version' => '1.0.0',
            'confirm_version_migration' => '1',
        ])->assertRedirect();

        $this->actingAs($admin)->post(route('blueprints.studio.validate', $blueprint))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->actingAs($admin)->get(route('blueprints.show', $blueprint))
            ->assertOk()
            ->assertSee('The action could not be completed.')
            ->assertSee('Validation failed.');

        $this->assertSame('draft', $blueprint->fresh()->status);
        $this->assertDatabaseMissing('blueprint_versions', ['blueprint_id' => $blueprint->id, 'version' => '1.0.1']);
    }

    public function test_ansible_artifact_requests_are_limited_to_safe_vm_facts_json_outputs(): void
    {
        $definition = app(WorkflowDraftAssistant::class)->generate('Configure an Nginx web server.');
        $definition['steps'][1]['config']['artifact_requests'] = [[
            'kind' => 'vm_facts',
            'display_name' => 'vm_stats.json',
        ]];
        $this->assertSame($definition, app(BlueprintWorkflowValidator::class)->validate($definition));

        $definition['steps'][1]['config']['artifact_requests'] = [[
            'kind' => 'arbitrary_file',
            'display_name' => '../../secrets.json',
        ]];
        try {
            app(BlueprintWorkflowValidator::class)->validate($definition);
            $this->fail('An uncontrolled Blueprint artifact request should be rejected.');
        } catch (ValidationException $exception) {
            $messages = implode(' ', $exception->errors()['workflow_definition']);
            $this->assertStringContainsString('unsupported artifact request', $messages);
        }
    }

    public function test_opentofu_step_must_be_first_and_use_the_controlled_module_catalogue(): void
    {
        $valid = $this->opentofuWorkflow();
        $this->assertSame($valid, app(BlueprintWorkflowValidator::class)->validate($valid));

        $invalid = $valid;
        $invalid['steps'][0]['config']['module_key'] = 'local/arbitrary_hcl';
        $invalid['steps'][0]['config']['inputs']['client_secret'] = 'unsafe';

        try {
            app(BlueprintWorkflowValidator::class)->validate($invalid);
            $this->fail('An unrestricted OpenTofu Blueprint step should be rejected.');
        } catch (ValidationException $exception) {
            $messages = implode(' ', $exception->errors()['workflow_definition']);
            $this->assertStringContainsString('approved Linux VM module', $messages);
            $this->assertStringContainsString('appears sensitive', $messages);
        }

        $invalidInputs = $valid;
        unset($invalidInputs['steps'][0]['config']['inputs']['region']);
        $invalidInputs['steps'][0]['config']['inputs']['invented_setting'] = true;
        try {
            app(BlueprintWorkflowValidator::class)->validate($invalidInputs);
            $this->fail('Inputs outside the indexed module contract should be rejected.');
        } catch (ValidationException $exception) {
            $messages = implode(' ', $exception->errors()['workflow_definition']);
            $this->assertStringContainsString('not declared by the indexed module: invented_setting', $messages);
            $this->assertStringContainsString('missing required indexed module values: region', $messages);
        }

        config(['services.deepseek.api_key' => null, 'services.workflow_authoring.url' => null]);
        $gcp = app(BlueprintDraftAssistant::class)
            ->generate('Build an Ubuntu VM and configure Nginx.', 'gcp', 'linux')['draft']['workflow_definition'];
        $gcp['steps'][0]['config']['inputs']['project_id'] = 'invented-project';
        try {
            app(BlueprintWorkflowValidator::class)->validate($gcp);
            $this->fail('A generated GCP workflow should not override its platform-bound project.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                "input 'project_id' must use the indexed platform binding",
                implode(' ', $exception->errors()['workflow_definition']),
            );
        }
    }

    public function test_opentofu_blueprint_pauses_for_exact_plan_approval_then_resumes_with_safe_outputs(): void
    {
        Queue::fake();
        $admin = $this->user('administrator');
        $account = CloudAccount::create([
            'name' => 'Blueprint AWS', 'provider' => 'aws', 'enabled' => true,
            'credentials' => [],
            'settings' => [
                'aws_workload_security_group_id' => 'sg-12345678',
                'connectivity_config' => ['key_name' => 'intelliconops-automation'],
            ],
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Blueprint IaC', 'slug' => 'blueprint-iac', 'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id, 'region' => 'eu-west-2', 'resource_group_name' => 'subnet-12345678',
        ]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id, 'cloud_account_id' => $account->id, 'owner_user_id' => $admin->id,
            'name' => 'blueprint-iac-01', 'provider' => 'aws', 'status' => 'requested', 'region' => 'eu-west-2',
            'resource_group_name' => 'subnet-12345678', 'size' => 't3.micro', 'image' => 'ubuntu-24.04',
            'os_disk_gb' => 20, 'network' => ['subnet_id' => 'subnet-12345678'], 'metadata' => [],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id, 'requested_by' => $admin->id, 'action' => 'create',
            'status' => JobStatus::Queued, 'idempotency_key' => 'blueprint-iac-checkpoint',
        ]);
        $workflow = $this->opentofuWorkflow();
        $workflow['steps'][0]['config']['inputs']['image'] = '{{ blueprint.image }}';
        RequestSnapshot::create([
            'provisioning_job_id' => $job->id, 'virtual_machine_id' => $vm->id,
            'blueprint_version' => '1.0.0',
            'request_params' => $vm->only(['name', 'region', 'size', 'image', 'os_disk_gb', 'network']),
            'workflow_definition' => $workflow,
            'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($workflow),
            'effective_policy' => [], 'approval_required' => 'auto-approved', 'requested_by' => $admin->id,
        ]);

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/iac/validate')) {
                return Http::response($this->iacValidationResponse());
            }
            if (str_ends_with($request->url(), '/v1/iac/plan')) {
                return Http::response([
                    ...$this->iacValidationResponse(),
                    'plan' => [
                        'summary' => ['add' => 1, 'change' => 0, 'destroy' => 0, 'replace' => 0],
                        'resources' => [], 'risk' => ['level' => 'low', 'reasons' => []],
                    ],
                    'plan_hash' => str_repeat('a', 64),
                    'saved_plan_reference' => 'iac-artifact://platform/deployment/runs/plan/tfplan.enc',
                    'plan_json_reference' => 'iac-artifact://platform/deployment/runs/plan/plan.json.enc',
                ]);
            }
            if (str_ends_with($request->url(), '/v1/iac/apply')) {
                return Http::response([
                    'ok' => true, 'opentofu_version' => '1.12.5',
                    'steps' => ['apply' => ['exit_code' => 0, 'duration_ms' => 10]],
                    'outputs' => [
                        'resource_id' => 'i-1234567890abcdef0', 'resource_name' => 'blueprint-iac-01',
                        'private_ip' => '10.0.0.25', 'public_ip' => null,
                    ],
                    'resources' => [[
                        'address' => 'aws_instance.vm', 'resource_type' => 'aws_instance',
                        'provider_name' => 'registry.opentofu.org/hashicorp/aws',
                        'provider_resource_type' => 'aws_instance', 'external_id' => 'i-1234567890abcdef0',
                        'display_name' => 'blueprint-iac-01', 'region' => 'eu-west-2',
                        'sanitized_attributes' => ['instance_type' => 't3.micro'],
                    ]],
                    'state_reference' => 'iac-artifact://platform/deployment/state/state.enc',
                ]);
            }
            if (str_ends_with($request->url(), '/v1/automation/execute')) {
                return Http::response(['ok' => true, 'changed' => true, 'output' => 'configured']);
            }

            return Http::response([], 404);
        });

        app(CloudWorker::class)->execute($job);
        Queue::assertPushed(PrepareBlueprintIacPlan::class);
        $iacStep = $job->fresh()->workflowRun->steps()->where('step_type', 'opentofu')->firstOrFail();
        $this->assertSame('running', $iacStep->status);
        $this->assertFalse($iacStep->run->steps()->where('step_type', 'provider')->exists());

        (new PrepareBlueprintIacPlan($iacStep->id))->handle(
            app(IacDeploymentManager::class), app(WorkflowTemplateResolver::class), app(IacBlueprintBindingContext::class)
        );
        $this->assertSame(JobStatus::PendingApproval, $job->fresh()->status);
        $this->assertSame('waiting_approval', $iacStep->fresh()->status);
        $deployment = $iacStep->fresh()->iacDeployment;
        $this->assertSame('ubuntu-24.04', $deployment->inputs['image']);
        $this->assertSame('sg-12345678', $deployment->inputs['security_group_id']);
        $this->assertSame('intelliconops-automation', $deployment->inputs['key_name']);
        $plan = $deployment->runs()->where('operation', 'plan')->firstOrFail();
        $this->assertSame('awaiting_approval', $plan->approval_status);

        $this->actingAs($admin)->post(route('jobs.approve', $job))->assertRedirect()->assertSessionHas('success');
        Queue::assertPushed(ApplyIacPlan::class);
        $applyRun = $deployment->runs()->where('operation', 'apply')->firstOrFail();
        (new ApplyIacPlan($applyRun->id))->handle(app(IacDeploymentManager::class));
        Queue::assertPushed(ProvisionVirtualMachine::class);

        app(CloudWorker::class)->execute($job->fresh());
        $this->assertSame(JobStatus::Succeeded, $job->fresh()->status);
        $this->assertSame('10.0.0.25', $vm->fresh()->private_ip);
        $this->assertSame($deployment->id, $vm->fresh()->iac_deployment_id);
        $this->assertSame(1, VirtualMachine::where('name', 'blueprint-iac-01')->count());
        $this->assertTrue($job->fresh()->workflowRun->steps->every(fn ($step) => $step->status === 'succeeded'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/automation/execute')
            && $request['step']['config']['variables']['target_ip'] === '10.0.0.25'
            && $request['remote_user'] === 'ubuntu');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/jobs/execute'));
    }

    public function test_gcp_blueprint_resolves_allowlisted_connection_bindings_without_credentials(): void
    {
        Queue::fake();
        config([
            'services.deepseek.api_key' => null,
            'services.workflow_authoring.url' => null,
        ]);
        $admin = $this->user('administrator');
        $account = CloudAccount::create([
            'name' => 'Blueprint GCP', 'provider' => 'gcp', 'enabled' => true,
            'credentials' => ['gcp_service_account_key' => 'must-not-enter-workflow-inputs'],
            'settings' => [
                'gcp_project_id' => 'example-project',
                'gcp_service_account_email' => 'worker@example-project.iam.gserviceaccount.com',
                'gcp_default_region' => 'europe-west2',
                'gcp_disk_encryption_key' => 'projects/example-project/locations/europe-west2/keyRings/intelliconops/cryptoKeys/boot-disk',
            ],
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Blueprint GCP', 'slug' => 'blueprint-gcp', 'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id, 'region' => 'europe-west2',
            'resource_group_name' => 'gcp-workloads',
        ]);
        $subnetwork = 'projects/example-project/regions/europe-west2/subnetworks/workloads';
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id, 'cloud_account_id' => $account->id, 'owner_user_id' => $admin->id,
            'name' => 'blueprint-gcp-01', 'provider' => 'gcp', 'status' => 'requested', 'region' => 'europe-west2',
            'resource_group_name' => 'gcp-workloads', 'size' => 'e2-small', 'image' => 'ubuntu-24.04',
            'os_disk_gb' => 20, 'network' => ['subnet_id' => $subnetwork, 'public_ip' => false], 'metadata' => [],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id, 'requested_by' => $admin->id, 'action' => 'create',
            'status' => JobStatus::Queued, 'idempotency_key' => 'blueprint-gcp-bindings',
        ]);
        $workflow = app(BlueprintDraftAssistant::class)
            ->generate('Build an Ubuntu VM and configure Nginx.', 'gcp', 'linux')['draft']['workflow_definition'];
        RequestSnapshot::create([
            'provisioning_job_id' => $job->id, 'virtual_machine_id' => $vm->id,
            'blueprint_version' => '1.0.0',
            'request_params' => $vm->only(['name', 'region', 'size', 'image', 'os_disk_gb', 'network']),
            'workflow_definition' => $workflow,
            'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($workflow),
            'effective_policy' => [], 'approval_required' => 'auto-approved', 'requested_by' => $admin->id,
        ]);

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/iac/validate')) {
                return Http::response($this->iacValidationResponse());
            }
            if (str_ends_with($request->url(), '/v1/iac/plan')) {
                return Http::response([
                    ...$this->iacValidationResponse(),
                    'plan' => [
                        'summary' => ['add' => 1, 'change' => 0, 'destroy' => 0, 'replace' => 0],
                        'resources' => [], 'risk' => ['level' => 'low', 'reasons' => []],
                    ],
                    'plan_hash' => str_repeat('b', 64),
                    'saved_plan_reference' => 'iac-artifact://platform/gcp/plan.enc',
                    'plan_json_reference' => 'iac-artifact://platform/gcp/plan.json.enc',
                ]);
            }

            return Http::response([], 404);
        });

        app(CloudWorker::class)->execute($job);
        $iacStep = $job->fresh()->workflowRun->steps()->where('step_type', 'opentofu')->firstOrFail();
        (new PrepareBlueprintIacPlan($iacStep->id))->handle(
            app(IacDeploymentManager::class), app(WorkflowTemplateResolver::class), app(IacBlueprintBindingContext::class)
        );

        $inputs = $iacStep->fresh()->iacDeployment->inputs;
        $this->assertSame('example-project', $inputs['project_id']);
        $this->assertSame('worker@example-project.iam.gserviceaccount.com', $inputs['service_account_email']);
        $this->assertSame('europe-west2-a', $inputs['zone']);
        $this->assertSame($subnetwork, $inputs['subnetwork']);
        $this->assertStringNotContainsString('must-not-enter-workflow-inputs', json_encode($inputs));
        $this->assertSame(JobStatus::PendingApproval, $job->fresh()->status);
    }

    public function test_mock_build_executes_snapshotted_workflow_as_tracked_steps(): void
    {
        $admin = $this->user('administrator');
        $owner = $this->user('vm_owner');
        $account = CloudAccount::create(['name' => 'Workflow simulator', 'provider' => 'mock', 'created_by' => $admin->id]);
        $group = VmGroup::create([
            'name' => 'Workflow test', 'slug' => 'workflow-test', 'owner_user_id' => $owner->id,
            'cloud_account_id' => $account->id, 'region' => 'uksouth', 'resource_group_name' => 'rg-workflow-test',
        ]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id, 'cloud_account_id' => $account->id, 'owner_user_id' => $owner->id,
            'name' => 'workflow-web-01', 'provider' => 'mock', 'status' => 'requested', 'region' => 'uksouth',
            'resource_group_name' => 'rg-workflow-test', 'network' => [], 'metadata' => [],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id, 'requested_by' => $owner->id,
            'action' => 'create', 'status' => JobStatus::Queued, 'idempotency_key' => 'workflow-test-key',
        ]);
        $workflow = app(WorkflowDraftAssistant::class)->generate('Configure an Nginx web server.');
        RequestSnapshot::create([
            'provisioning_job_id' => $job->id, 'virtual_machine_id' => $vm->id,
            'blueprint_version' => '1.0.0', 'request_params' => [],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'private_ip' => ['type' => 'string'],
                    'service_name' => ['type' => 'string'],
                ],
                'required' => ['private_ip', 'service_name'],
                'additionalProperties' => false,
            ],
            'workflow_definition' => $workflow,
            'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($workflow),
            'effective_policy' => [], 'approval_required' => 'auto-approved', 'requested_by' => $owner->id,
        ]);

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/jobs/execute')) {
                return Http::response([
                    'ok' => true, 'job_id' => 1,
                    'result' => ['external_id' => 'mock-vm-1', 'status' => 'running', 'private_ip' => '10.0.0.10'],
                    'resources' => [],
                ]);
            }
            if (str_ends_with($request->url(), '/v1/automation/execute')) {
                return Http::response([
                    'ok' => true,
                    'changed' => $request['step']['type'] === 'ansible',
                    'output' => 'simulated',
                    'declared_outputs' => $request['step']['type'] === 'ansible' ? ['service_name' => 'nginx'] : [],
                ]);
            }

            return Http::response([], 404);
        });

        app(CloudWorker::class)->execute($job);

        $this->assertSame(JobStatus::Succeeded, $job->fresh()->status);
        $this->assertSame('running', $vm->fresh()->status);
        $steps = $job->fresh()->workflowRun->steps;
        $this->assertSame(6, $steps->count());
        $this->assertSame(['preflight', 'provider', 'guest_ready', 'ansible', 'health_check', 'notification'], $steps->pluck('step_type')->all());
        $this->assertTrue($steps->every(fn ($step) => $step->status === 'succeeded'));
        $this->assertSame($job->requestSnapshot->workflow_checksum, $job->fresh()->result['workflow_checksum']);
        $this->assertSame(
            ['private_ip' => '10.0.0.10', 'service_name' => 'nginx'],
            $job->fresh()->result['blueprint_outputs'],
        );
        $this->assertSame($job->fresh()->result['blueprint_outputs'], $job->fresh()->workflowRun->context['blueprint_outputs']);
        $this->actingAs($admin)->get(route('jobs.show', $job))
            ->assertOk()
            ->assertSee('Blueprint outputs')
            ->assertSee('service_name')
            ->assertSee('nginx');
        Http::assertSentCount(4);
    }

    public function test_catalogue_request_snapshots_the_published_workflow_before_queueing(): void
    {
        Queue::fake();
        $admin = $this->user('administrator');
        $owner = $this->user('vm_owner');
        $blueprint = $this->blueprint();
        $account = CloudAccount::create(['name' => 'Request simulator', 'provider' => 'mock', 'created_by' => $admin->id]);
        $group = VmGroup::create([
            'name' => 'Request workflow', 'slug' => 'request-workflow', 'owner_user_id' => $owner->id,
            'cloud_account_id' => $account->id, 'region' => 'uksouth', 'resource_group_name' => 'rg-request-workflow',
        ]);
        $group->members()->attach($owner, ['role' => 'vm_owner']);
        $blueprint->groupAccesses()->create([
            'vm_group_id' => $group->id,
            'allowed_roles' => ['vm_owner'],
        ]);

        $this->actingAs($owner)->post(route('virtual-machines.store'), [
            'vm_group_id' => $group->id,
            'blueprint_id' => $blueprint->id,
            'name' => 'catalogue-web-01',
            'size' => 'sim-medium',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'os_disk_gb' => 32,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $snapshot = RequestSnapshot::firstOrFail();
        $published = $blueprint->versions()->where('version', '1.0.0')->firstOrFail();
        $this->assertSame($published->workflow_definition, $snapshot->workflow_definition);
        $this->assertSame($published->workflow_checksum, $snapshot->workflow_checksum);
        Queue::assertPushed(ProvisionVirtualMachine::class);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->firstOrFail()->id]);
    }

    private function blueprint(): Blueprint
    {
        $workflow = app(WorkflowDraftAssistant::class)->generate('Configure an Nginx web server.');
        $blueprint = Blueprint::create([
            'name' => 'test-web-service', 'label' => 'Test web service', 'category' => 'Applications',
            'version' => '1.0.0', 'status' => 'published', 'provider' => 'mock',
            'schema' => ['type' => 'object', 'properties' => []], 'workflow_definition' => $workflow,
        ]);
        $blueprint->versions()->create([
            'version' => '1.0.0', 'status' => 'published', 'schema' => $blueprint->schema,
            'workflow_definition' => $workflow,
            'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($workflow),
            'published_at' => now(),
        ]);

        return $blueprint;
    }

    private function opentofuWorkflow(): array
    {
        return [
            'version' => 1,
            'steps' => [
                [
                    'key' => 'create_vm', 'name' => 'Create VM with OpenTofu', 'type' => 'opentofu',
                    'timeout_seconds' => 900, 'retries' => 0, 'on_failure' => 'fail',
                    'config' => [
                        'module_key' => 'aws/linux_vm', 'module_version' => '1.0.0',
                        'inputs' => [
                            'name' => '{{ inputs.name }}', 'region' => '{{ inputs.region }}',
                            'instance_type' => '{{ inputs.size }}', 'image' => 'ubuntu-24.04',
                            'subnet_id' => '{{ inputs.network.subnet_id }}',
                            'security_group_id' => '{{ platform.cloud_account.workload_security_group_id }}',
                            'key_name' => '{{ platform.cloud_account.key_name }}',
                            'root_volume_gb' => '{{ inputs.os_disk_gb }}', 'associate_public_ip' => false,
                            'tags' => ['environment' => 'test'],
                        ],
                    ],
                ],
                [
                    'key' => 'configure_vm', 'name' => 'Configure VM', 'type' => 'ansible',
                    'depends_on' => ['create_vm'], 'timeout_seconds' => 600, 'retries' => 0, 'on_failure' => 'fail',
                    'config' => [
                        'playbook' => "---\n- name: Configure host\n  hosts: all\n  tasks:\n    - name: Ping\n      ansible.builtin.ping:\n",
                        'variables' => ['target_ip' => '{{ steps.create_vm.outputs.private_ip }}'],
                    ],
                ],
            ],
        ];
    }

    private function iacValidationResponse(): array
    {
        $step = ['exit_code' => 0, 'duration_ms' => 5, 'timed_out' => false, 'cancelled' => false, 'output_truncated' => false];

        return [
            'ok' => true, 'opentofu_version' => '1.12.5',
            'steps' => ['init' => $step, 'fmt' => $step, 'validate' => $step],
            'diagnostics' => [], 'error_code' => null,
        ];
    }
}
