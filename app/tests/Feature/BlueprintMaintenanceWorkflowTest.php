<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\RequestSnapshot;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Models\WorkflowSecret;
use App\Services\BlueprintMaintenanceService;
use App\Services\BlueprintWorkflowValidator;
use App\Services\CloudWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BlueprintMaintenanceWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_vm_manager_can_queue_immutable_blueprint_maintenance_workflow(): void
    {
        Queue::fake();
        [$owner, $vm, $action] = $this->fixture();
        $vm->blueprint->createNewDraft('1.1.0', $owner->id);
        $vm->blueprint->update(['maintenance_actions' => []]);

        $this->actingAs($owner)
            ->get(route('virtual-machines.show', $vm))
            ->assertOk()
            ->assertSee('Synchronize PostgreSQL password');

        $response = $this->actingAs($owner)->post(route('virtual-machines.maintenance', [
            $vm,
            'synchronize_postgres_password',
        ]));

        $job = ProvisioningJob::query()->where('action', 'blueprint.synchronize_postgres_password')->firstOrFail();
        $response->assertRedirect(route('jobs.show', $job));
        $this->assertSame(JobStatus::Queued, $job->status);
        $this->assertSame('appuser', $job->requestSnapshot->request_params['blueprint_inputs']['db_user']);
        $this->assertSame('1.0.0', $job->requestSnapshot->blueprint_version);
        $this->assertSame($action['workflow_checksum'], $job->requestSnapshot->workflow_checksum);
        Queue::assertPushed(ManageVirtualMachine::class, fn ($queued) => $queued->provisioningJobId === $job->id);
    }

    public function test_worker_executes_maintenance_workflow_without_provider_lifecycle_call(): void
    {
        Queue::fake();
        [$owner, $vm] = $this->fixture();
        WorkflowSecret::create([
            'name' => 'POSTGRES_ADMIN_PASSWORD',
            'label' => 'PG ADMIN PWD',
            'type' => 'password',
            'purpose' => 'Test maintenance workflow',
            'value' => 'test-vault-password',
            'created_by' => $owner->id,
        ]);
        [$job] = app(BlueprintMaintenanceService::class)->queue(
            $vm,
            'synchronize_postgres_password',
            $owner,
        );
        Http::fake([
            '*/v1/automation/execute' => Http::response([
                'ok' => true,
                'changed' => true,
                'output' => 'completed',
                'details' => [],
            ]),
        ]);

        app(CloudWorker::class)->execute($job);

        $this->assertSame(JobStatus::Succeeded, $job->fresh()->status);
        $this->assertSame('running', $vm->fresh()->status);
        $this->assertSame('succeeded', $job->workflowRun->fresh()->status);
        $this->assertSame(2, $job->workflowRun->steps()->where('status', 'succeeded')->count());
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/jobs/execute'));
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/v1/automation/execute')) {
                return false;
            }
            $config = $request['step']['config'] ?? [];

            return ! isset($config['secret_references'])
                && ($config['variables']['postgres_admin_password'] ?? null) === 'test-vault-password';
        });
    }

    /** @return array{User, VirtualMachine, array} */
    private function fixture(): array
    {
        $owner = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $workflow = [
            'version' => 1,
            'steps' => [
                [
                    'key' => 'wait_for_guest', 'name' => 'Wait for SSH readiness', 'type' => 'guest_ready',
                    'config' => ['port' => 22], 'retries' => 0, 'depends_on' => [],
                    'on_failure' => 'fail', 'timeout_seconds' => 60,
                ],
                [
                    'key' => 'synchronize_postgres_password', 'name' => 'Synchronize PostgreSQL role password', 'type' => 'ansible',
                    'config' => [
                        'playbook' => "---\n- name: Synchronize password\n  hosts: all\n  tasks:\n    - ansible.builtin.debug:\n        msg: complete\n",
                        'variables' => ['db_user' => '{{ inputs.db_user }}'],
                        'secret_references' => ['postgres_admin_password' => 'vault://POSTGRES_ADMIN_PASSWORD'],
                    ],
                    'retries' => 0, 'depends_on' => ['wait_for_guest'],
                    'on_failure' => 'fail', 'timeout_seconds' => 60,
                ],
            ],
        ];
        $checksum = app(BlueprintWorkflowValidator::class)->checksum($workflow);
        $action = [
            'key' => 'synchronize_postgres_password',
            'label' => 'Synchronize PostgreSQL password',
            'description' => 'Updates the database role password.',
            'workflow_definition' => $workflow,
            'workflow_checksum' => $checksum,
        ];
        $blueprint = Blueprint::create([
            'name' => 'postgres-maintenance-test', 'label' => 'PostgreSQL test', 'category' => 'Applications',
            'version' => '1.0.0', 'status' => 'published', 'provider' => 'mock',
            'schema' => ['type' => 'object', 'properties' => []],
            'maintenance_actions' => [$action],
        ]);
        $blueprint->publishVersion('Test maintenance action', $owner->id);
        $account = CloudAccount::create([
            'name' => 'Maintenance simulator', 'provider' => 'mock', 'created_by' => $owner->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Maintenance group', 'slug' => 'maintenance-group', 'owner_user_id' => $owner->id,
            'cloud_account_id' => $account->id, 'region' => 'uksouth', 'resource_group_name' => 'rg-maintenance',
        ]);
        $group->members()->attach($owner, ['role' => 'vm_owner']);
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id, 'cloud_account_id' => $account->id, 'blueprint_id' => $blueprint->id,
            'owner_user_id' => $owner->id, 'name' => 'postgres-01', 'provider' => 'mock', 'status' => 'running',
            'external_id' => 'mock/postgres-01', 'region' => 'uksouth', 'resource_group_name' => 'rg-maintenance',
            'size' => 'Standard_B2s', 'image' => 'mock:image:test:1', 'os_disk_gb' => 32,
            'private_ip' => '192.0.2.20',
        ]);
        $build = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id, 'requested_by' => $owner->id,
            'action' => 'create', 'status' => JobStatus::Succeeded,
        ]);
        RequestSnapshot::create([
            'provisioning_job_id' => $build->id, 'virtual_machine_id' => $vm->id,
            'blueprint_id' => $blueprint->id, 'blueprint_version' => '1.0.0',
            'request_params' => ['blueprint_inputs' => ['db_name' => 'appdb', 'db_user' => 'appuser']],
            'effective_policy' => [], 'approval_required' => 'auto-approved', 'requested_by' => $owner->id,
        ]);

        return [$owner, $vm, $action];
    }
}
