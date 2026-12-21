<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Models\AutomationRun;
use App\Models\AutomationStepRun;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\AutomationWorkflowPublicationService;
use App\Services\AutomationWorkflowRunner;
use App\Services\AutomationWorkflowRunService;
use App\Services\BlueprintExecutionService;
use App\Services\BlueprintWorkflowValidator;
use App\Services\CloudWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AutomationWorkflowRunServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_persists_a_complete_reloadable_run_context(): void
    {
        [$admin, $version, $vm] = $this->fixture();

        $run = app(AutomationWorkflowRunService::class)->start(
            $version,
            $vm,
            ['service_name' => 'apache2'],
            $admin,
        );
        $loaded = AutomationRun::query()->with('stepRuns.versionStep')->findOrFail($run->id);

        $this->assertSame(AutomationRun::QUEUED, $loaded->status);
        $this->assertSame(['service_name' => 'apache2'], $loaded->workflow_inputs);
        $this->assertSame($version->definition_checksum, $loaded->context['definition_checksum']);
        $this->assertSame($vm->id, $loaded->context['target']['virtual_machine_id']);
        $this->assertSame(['gather_facts', 'install_service'], array_keys($loaded->context['steps']));
        $this->assertSame([AutomationStepRun::PENDING, AutomationStepRun::PENDING], $loaded->stepRuns->pluck('status')->all());
        $this->assertSame(['gather_facts', 'install_service'], $loaded->stepRuns->pluck('versionStep.step_key')->all());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.run_started',
            'auditable_id' => $run->id,
        ]);
    }

    public function test_start_persists_a_target_set_and_binds_each_step_to_its_node_vm(): void
    {
        [$admin, $version, $vm] = $this->fixture(stepRoles: ['install_service' => 'db']);
        $dbVm = $this->additionalVm($admin, $vm, 'workflow-runtime-02', '192.0.2.51');

        $run = app(AutomationWorkflowRunService::class)->start(
            $version,
            $vm,
            ['service_name' => 'apache2'],
            $admin,
            ['db' => [$dbVm->id]],
        );

        $this->assertSame(['db' => [$dbVm->id]], $run->target_set);
        $this->assertSame($vm->id, $run->context['target']['virtual_machine_id']);
        $this->assertSame(['db' => [$dbVm->id]], $run->context['target']['target_set']);

        $gather = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $install = $run->stepRuns()->where('sequence', 1)->firstOrFail();
        $this->assertSame($vm->id, $gather->node_vm_id);
        $this->assertSame($dbVm->id, $install->node_vm_id);
        $this->assertSame('db', $install->versionStep->target_role);
        $this->assertSame($dbVm->id, $run->context['steps']['install_service']['target']['virtual_machine_id']);
    }

    public function test_runner_queues_role_bound_steps_against_their_role_vm(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(stepRoles: ['install_service' => 'db']);
        $dbVm = $this->additionalVm($admin, $vm, 'workflow-runtime-02', '192.0.2.51');
        $runner = app(AutomationWorkflowRunner::class);

        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin, ['db' => [$dbVm->id]]);

        $gather = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $this->assertSame($vm->id, $gather->node_vm_id);
        $this->assertSame($vm->id, $gather->provisioningJob->virtual_machine_id);
        $this->assertNull($run->stepRuns()->where('sequence', 1)->firstOrFail()->provisioning_job_id);

        $gather->provisioningJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['package_manager' => 'apt']],
            'finished_at' => now(),
        ]);
        $run = $runner->advanceForJob($gather->provisioningJob)->fresh();

        $install = $run->stepRuns()->where('sequence', 1)->firstOrFail();
        $this->assertSame($dbVm->id, $install->node_vm_id);
        $this->assertSame($dbVm->id, $install->provisioningJob->virtual_machine_id);
        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());
        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $dbVm->id)->count());
    }

    public function test_start_rejects_unknown_missing_and_fan_out_role_assignments(): void
    {
        [$admin, $version, $vm] = $this->fixture(stepRoles: ['install_service' => 'db']);
        $dbVm = $this->additionalVm($admin, $vm, 'workflow-runtime-02', '192.0.2.51');
        $runs = app(AutomationWorkflowRunService::class);

        try {
            $runs->start($version, $vm, ['service_name' => 'apache2'], $admin, [
                'db' => [$dbVm->id],
                'lb' => [$dbVm->id],
            ]);
            $this->fail('An unknown role should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('declares roles not referenced by any step: lb', $this->messages($exception));
        }

        try {
            $runs->start($version, $vm, ['service_name' => 'apache2'], $admin, []);
            $this->fail('A missing role should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('missing a VM for role: db', $this->messages($exception));
        }

        try {
            $runs->start($version, $vm, ['service_name' => 'apache2'], $admin, ['db' => [$dbVm->id, $vm->id]]);
            $this->fail('A multi-node single-target role should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('must contain exactly one VM', $this->messages($exception));
        }
    }

    public function test_start_persists_a_multi_node_target_set_for_a_fan_out_role(): void
    {
        [$admin, $version, $vm] = $this->fixture(
            stepRoles: ['install_service' => 'web'],
            stepFanOut: ['install_service'],
        );
        $web1 = $this->additionalVm($admin, $vm, 'workflow-web-01', '192.0.2.51');
        $web2 = $this->additionalVm($admin, $vm, 'workflow-web-02', '192.0.2.52');

        $run = app(AutomationWorkflowRunService::class)->start(
            $version,
            $vm,
            ['service_name' => 'apache2'],
            $admin,
            ['web' => [$web1->id, $web2->id]],
        );

        $this->assertSame(['web' => [$web1->id, $web2->id]], $run->target_set);
        $parent = $run->stepRuns()->where('sequence', 1)->firstOrFail();
        $this->assertNull($parent->node_vm_id);
        $this->assertTrue($parent->versionStep->fan_out);
        $this->assertSame(
            [$web1->id, $web2->id],
            array_column($run->context['steps']['install_service']['target']['virtual_machines'], 'virtual_machine_id'),
        );
    }

    public function test_runner_fans_out_a_step_to_every_node_and_succeeds_only_when_all_succeed(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(
            stepRoles: ['install_service' => 'web'],
            stepFanOut: ['install_service'],
        );
        $web1 = $this->additionalVm($admin, $vm, 'workflow-web-01', '192.0.2.51');
        $web2 = $this->additionalVm($admin, $vm, 'workflow-web-02', '192.0.2.52');
        $runner = app(AutomationWorkflowRunner::class);

        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin, ['web' => [$web1->id, $web2->id]]);

        $gather = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $this->assertSame($vm->id, $gather->node_vm_id);
        $this->assertSame($vm->id, $gather->provisioningJob->virtual_machine_id);

        $gather->provisioningJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['package_manager' => 'apt']],
            'finished_at' => now(),
        ]);
        $run = $runner->advanceForJob($gather->provisioningJob)->fresh();

        $parent = $run->stepRuns()->where('sequence', 1)->firstOrFail();
        $this->assertSame(AutomationStepRun::RUNNING, $parent->status);
        $this->assertNull($parent->node_vm_id);

        $children = $parent->childStepRuns()->orderBy('sequence_in_fanout')->get();
        $this->assertCount(2, $children);
        $this->assertSame([$web1->id, $web2->id], $children->pluck('node_vm_id')->all());
        $this->assertSame([0, 1], $children->pluck('sequence_in_fanout')->all());
        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $web1->id)->count());
        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $web2->id)->count());

        $children[0]->provisioningJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['service_state' => 'running']],
            'finished_at' => now(),
        ]);
        $run = $runner->advanceForJob($children[0]->provisioningJob)->fresh();

        $this->assertSame(AutomationRun::RUNNING, $run->status);
        $this->assertSame(AutomationStepRun::RUNNING, $parent->fresh()->status);

        $children[1]->provisioningJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['service_state' => 'running']],
            'finished_at' => now(),
        ]);
        $run = $runner->advanceForJob($children[1]->provisioningJob)->fresh();

        $this->assertSame(AutomationStepRun::SUCCEEDED, $parent->fresh()->status);
        $this->assertSame(AutomationRun::SUCCEEDED, $run->status);
        $this->assertSame(2, $parent->fresh()->verification_results['node_count']);
    }

    public function test_fan_out_stops_the_run_when_a_node_fails(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(
            stepRoles: ['install_service' => 'web'],
            stepFanOut: ['install_service'],
        );
        $web1 = $this->additionalVm($admin, $vm, 'workflow-web-01', '192.0.2.51');
        $web2 = $this->additionalVm($admin, $vm, 'workflow-web-02', '192.0.2.52');
        $runner = app(AutomationWorkflowRunner::class);

        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin, ['web' => [$web1->id, $web2->id]]);
        $gather = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $gather->provisioningJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['package_manager' => 'apt']],
            'finished_at' => now(),
        ]);
        $run = $runner->advanceForJob($gather->provisioningJob)->fresh();

        $parent = $run->stepRuns()->where('sequence', 1)->firstOrFail();
        $children = $parent->childStepRuns()->orderBy('sequence_in_fanout')->get();

        $children[0]->provisioningJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['service_state' => 'running']],
            'finished_at' => now(),
        ]);
        $runner->advanceForJob($children[0]->provisioningJob);

        $children[1]->provisioningJob->update([
            'status' => JobStatus::Failed,
            'provider_error_code' => 'AutomationStepFailed',
            'error' => 'Ansible task returned a terminal failure.',
            'finished_at' => now(),
        ]);
        $run = $runner->advanceForJob($children[1]->provisioningJob)->fresh();

        $this->assertSame(AutomationStepRun::FAILED, $children[1]->fresh()->status);
        $this->assertSame(AutomationStepRun::FAILED, $parent->fresh()->status);
        $this->assertSame(AutomationRun::FAILED, $run->status);
        $this->assertStringContainsString('Ansible task', $run->error);
    }

    public function test_fan_in_aggregates_fan_out_outputs_into_a_downstream_list(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fanInFixture();
        $web1 = $this->additionalVm($admin, $vm, 'workflow-web-01', '192.0.2.51');
        $web2 = $this->additionalVm($admin, $vm, 'workflow-web-02', '192.0.2.52');
        $runner = app(AutomationWorkflowRunner::class);

        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin, ['web' => [$web1->id, $web2->id]]);
        $probe = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $children = $probe->childStepRuns()->orderBy('sequence_in_fanout')->get();
        $this->assertCount(2, $children);

        $children[0]->provisioningJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['node_id' => 'web-01']],
            'finished_at' => now(),
        ]);
        $runner->advanceForJob($children[0]->provisioningJob);

        $children[1]->provisioningJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['node_id' => 'web-02']],
            'finished_at' => now(),
        ]);
        $run = $runner->advanceForJob($children[1]->provisioningJob)->fresh();

        $consumer = $run->stepRuns()->where('sequence', 1)->firstOrFail();
        $this->assertSame(['nodes' => ['web-01', 'web-02']], $consumer->resolved_inputs);
        $this->assertSame($vm->id, $consumer->provisioningJob->virtual_machine_id);
    }

    public function test_a_join_step_runs_on_the_first_node_of_its_role_after_the_fan_out_joins(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->joinFixture();
        $web1 = $this->additionalVm($admin, $vm, 'workflow-web-01', '192.0.2.51');
        $web2 = $this->additionalVm($admin, $vm, 'workflow-web-02', '192.0.2.52');
        $runner = app(AutomationWorkflowRunner::class);

        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin, ['web' => [$web1->id, $web2->id]]);
        $probe = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $children = $probe->childStepRuns()->orderBy('sequence_in_fanout')->get();
        $this->assertCount(2, $children);

        // The join step must not run while the fan-out group is incomplete.
        $this->assertNull($run->stepRuns()->where('sequence', 1)->firstOrFail()->provisioning_job_id);

        foreach ($children as $child) {
            $child->provisioningJob->update([
                'status' => JobStatus::Succeeded,
                'result' => ['blueprint_outputs' => ['node_id' => $child->nodeVm->name]],
                'finished_at' => now(),
            ]);
            $run = $runner->advanceForJob($child->provisioningJob)->fresh();
        }

        $join = $run->stepRuns()->where('sequence', 1)->firstOrFail();
        $this->assertSame($web1->id, $join->node_vm_id);
        $this->assertSame($web1->id, $join->provisioningJob->virtual_machine_id);
    }

    public function test_outputs_flow_to_the_next_step_across_persisted_context_and_job_boundaries(): void
    {
        Queue::fake();
        [$admin, $version, $vm, $blueprints] = $this->fixture();
        $runs = app(AutomationWorkflowRunService::class);
        $run = $runs->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $first = $run->stepRuns()->where('sequence', 0)->firstOrFail();

        $firstInputs = $runs->resolveStepInputs($first);
        $this->assertSame(['service_name' => 'apache2'], $firstInputs);
        [$firstJob] = app(BlueprintExecutionService::class)->queue($blueprints[0], $vm, $firstInputs, $admin);
        $runs->linkJob($first->fresh(), $firstJob);
        $firstJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['package_manager' => 'apt']],
            'finished_at' => now(),
        ]);
        $first = $runs->synchronizeJob(AutomationStepRun::findOrFail($first->id));

        $this->assertSame(AutomationStepRun::SUCCEEDED, $first->status);
        $this->assertSame(['package_manager' => 'apt'], $first->outputs);
        $this->assertSame('apt', $first->run->context['steps']['gather_facts']['outputs']['package_manager']);

        $second = AutomationStepRun::query()
            ->where('automation_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();
        $secondInputs = $runs->resolveStepInputs($second);

        $this->assertSame([
            'ensure_state' => 'running',
            'service_name' => 'apache2',
            'package_manager' => 'apt',
        ], $secondInputs);
        [$secondJob] = app(BlueprintExecutionService::class)->queue($blueprints[1], $vm, $secondInputs, $admin);
        $runs->linkJob($second->fresh(), $secondJob);
        $secondJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['service_state' => 'running']],
            'finished_at' => now(),
        ]);
        $second = $runs->synchronizeJob(AutomationStepRun::findOrFail($second->id));

        $completed = $second->run->fresh();
        $this->assertSame(AutomationStepRun::SUCCEEDED, $second->status);
        $this->assertSame(AutomationRun::SUCCEEDED, $completed->status);
        $this->assertNotNull($completed->completed_at);
        $this->assertSame('running', $completed->context['steps']['install_service']['outputs']['service_state']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.run_succeeded',
            'auditable_id' => $run->id,
        ]);
    }

    public function test_a_step_waits_for_its_predecessor_and_rejects_invalid_job_outputs(): void
    {
        Queue::fake();
        [$admin, $version, $vm, $blueprints] = $this->fixture();
        $runs = app(AutomationWorkflowRunService::class);
        $run = $runs->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $first = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $second = $run->stepRuns()->where('sequence', 1)->firstOrFail();

        try {
            $runs->resolveStepInputs($second);
            $this->fail('The second step should wait for the first step.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                "is waiting for 'gather_facts'",
                implode(' ', $exception->errors()['automation_workflow_run']),
            );
        }

        $firstInputs = $runs->resolveStepInputs($first);
        [$job] = app(BlueprintExecutionService::class)->queue($blueprints[0], $vm, $firstInputs, $admin);
        $runs->linkJob($first->fresh(), $job);
        $job->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => []],
            'finished_at' => now(),
        ]);

        try {
            $runs->synchronizeJob(AutomationStepRun::findOrFail($first->id));
            $this->fail('A succeeded job with invalid declared outputs must fail the Workflow run.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'Blueprint outputs are missing required fields: package_manager.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(AutomationStepRun::FAILED, $first->fresh()->status);
        $this->assertSame(AutomationRun::FAILED, $run->fresh()->status);
        $this->assertStringContainsString('package_manager', $run->fresh()->error);
    }

    public function test_runner_automatically_executes_four_steps_in_sequence(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(fourSteps: true);
        $runner = app(AutomationWorkflowRunner::class);

        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin);

        $this->assertSame(1, $run->stepRuns()->whereNotNull('provisioning_job_id')->count());
        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());

        $outputs = [
            ['package_manager' => 'apt'],
            ['service_state' => 'running'],
            ['deployment_url' => 'http://192.0.2.50/'],
            ['http_status' => '200', 'content_confirmed' => true],
        ];

        foreach ($outputs as $sequence => $stepOutputs) {
            $step = $run->stepRuns()->where('sequence', $sequence)->firstOrFail();
            $job = $step->provisioningJob()->firstOrFail();
            $job->update([
                'status' => JobStatus::Succeeded,
                'result' => ['blueprint_outputs' => $stepOutputs],
                'finished_at' => now(),
            ]);

            $run = $runner->advanceForJob($job)->fresh();
            $this->assertSame(AutomationStepRun::SUCCEEDED, $step->fresh()->status);
            $this->assertSame(min($sequence + 2, 4), $run->stepRuns()->whereNotNull('provisioning_job_id')->count());
        }

        $this->assertSame(AutomationRun::SUCCEEDED, $run->status);
        $this->assertSame(4, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());
        $this->assertSame(
            ['service_name' => 'apache2', 'service_state' => 'running'],
            $run->stepRuns()->where('sequence', 2)->firstOrFail()->resolved_inputs,
        );
        $this->assertSame(
            ['deployment_url' => 'http://192.0.2.50/'],
            $run->stepRuns()->where('sequence', 3)->firstOrFail()->resolved_inputs,
        );
        Queue::assertPushed(ManageVirtualMachine::class, 4);
    }

    public function test_runner_reentry_does_not_create_a_duplicate_step_job(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture();
        $runner = app(AutomationWorkflowRunner::class);

        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $runner->advance($run->fresh());

        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());
        $this->assertSame(1, $run->stepRuns()->whereNotNull('provisioning_job_id')->count());
    }

    public function test_runner_pauses_and_resumes_at_blueprint_approval(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(firstStepApproval: true);
        $managerRole = Role::create([
            'name' => 'automation_workflow_manager',
            'label' => 'Automation Workflow manager',
            'permissions' => ['virtual_machines.manage', 'jobs.view'],
        ]);
        $manager = User::factory()->create(['role_id' => $managerRole->id]);
        $vm->group->members()->attach($manager, ['role' => GroupRole::Member->value]);
        $vm->update(['owner_user_id' => $manager->id]);
        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start($version, $vm->fresh(), ['service_name' => 'apache2'], $manager);
        $first = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $job = $first->provisioningJob()->firstOrFail();

        $this->assertSame(JobStatus::PendingApproval, $job->status);
        $this->assertSame(AutomationStepRun::WAITING_APPROVAL, $first->status);
        $this->assertSame(AutomationRun::WAITING_APPROVAL, $run->status);
        Queue::assertNotPushed(ManageVirtualMachine::class);

        $this->actingAs($admin)
            ->post(route('jobs.approve', $job))
            ->assertRedirect();
        $run = $run->fresh();

        $this->assertSame(AutomationRun::RUNNING, $run->status);
        $this->assertSame(AutomationStepRun::QUEUED, $first->fresh()->status);
        $this->assertSame(JobStatus::Queued, $job->fresh()->status);
        Queue::assertPushed(ManageVirtualMachine::class, 1);
    }

    public function test_retry_reuses_the_prior_approval_decision_without_pausing_again(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(
            firstStepApproval: true,
            firstStepRetryPolicy: ['max_attempts' => 2, 'backoff_seconds' => 0],
        );
        $managerRole = Role::create([
            'name' => 'workflow_retry_manager',
            'label' => 'Workflow retry manager',
            'permissions' => ['virtual_machines.manage', 'jobs.view'],
        ]);
        $manager = User::factory()->create(['role_id' => $managerRole->id]);
        $vm->group->members()->attach($manager, ['role' => GroupRole::Member->value]);
        $vm->update(['owner_user_id' => $manager->id]);
        $run = app(AutomationWorkflowRunner::class)->start(
            $version,
            $vm->fresh(),
            ['service_name' => 'apache2'],
            $manager,
        );
        $firstJob = $run->stepRuns()->firstOrFail()->provisioningJob;

        $this->actingAs($admin)->post(route('jobs.approve', $firstJob))->assertRedirect();
        $firstJob->refresh()->update([
            'status' => JobStatus::Failed,
            'provider_error_code' => 'RequestException',
            'error' => 'Temporary worker connection failure.',
            'finished_at' => now(),
        ]);
        app(AutomationWorkflowRunner::class)->advanceForJob($firstJob);

        $step = $run->stepRuns()->firstOrFail();
        $retryJob = $step->provisioningJob;
        $this->assertSame(JobStatus::Queued, $retryJob->status);
        $this->assertSame($admin->id, $retryJob->approved_by);
        $this->assertSame('reused-approval', $retryJob->requestSnapshot->approval_required);
        $this->assertSame($firstJob->id, $retryJob->requestSnapshot->effective_policy['approval_evidence_job_id']);
    }

    public function test_runner_stops_when_a_child_output_contract_fails(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture();
        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $first = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $job = $first->provisioningJob()->firstOrFail();
        $job->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => []],
            'finished_at' => now(),
        ]);

        $run = $runner->advanceForJob($job)->fresh();

        $this->assertSame(AutomationRun::FAILED, $run->status);
        $this->assertSame(AutomationStepRun::FAILED, $first->fresh()->status);
        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());
        $this->assertNull($run->stepRuns()->where('sequence', 1)->firstOrFail()->provisioning_job_id);
    }

    public function test_false_condition_persists_evidence_and_skips_the_step_without_creating_a_job(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(secondStepCondition: [
            'source' => '{{ steps.gather_facts.outputs.package_manager }}',
            'operator' => 'equals',
            'value' => 'dnf',
        ]);
        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $firstJob = $run->stepRuns()->where('sequence', 0)->firstOrFail()->provisioningJob;
        $firstJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['package_manager' => 'apt']],
            'finished_at' => now(),
        ]);

        $run = $runner->advanceForJob($firstJob)->fresh('stepRuns.versionStep');
        $skipped = $run->stepRuns->where('sequence', 1)->first();

        $this->assertSame(AutomationRun::SUCCEEDED, $run->status);
        $this->assertSame(AutomationStepRun::SKIPPED, $skipped->status);
        $this->assertSame('apt', $skipped->condition_result['actual']);
        $this->assertSame('dnf', $skipped->condition_result['expected']);
        $this->assertFalse($skipped->condition_result['result']);
        $this->assertSame('not_applicable', $skipped->verification_status);
        $this->assertNull($skipped->provisioning_job_id);
        $this->assertNull($skipped->request_snapshot_id);
        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());
        $this->assertSame('skipped', $run->context['steps']['install_service']['status']);
        $this->assertFalse($run->context['steps']['install_service']['condition_result']['result']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.step_skipped',
            'auditable_id' => $skipped->id,
        ]);

        $this->actingAs($admin)
            ->get(route('workflows.runs.show', $run))
            ->assertOk()
            ->assertSee('Condition evaluated false')
            ->assertSee('No Blueprint Job was created');
    }

    public function test_true_condition_survives_reentry_and_executes_the_step_once(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(secondStepCondition: [
            'source' => '{{ steps.gather_facts.outputs.package_manager }}',
            'operator' => 'in',
            'value' => ['apt', 'dnf'],
        ]);
        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $firstJob = $run->stepRuns()->where('sequence', 0)->firstOrFail()->provisioningJob;
        $firstJob->update([
            'status' => JobStatus::Succeeded,
            'result' => ['blueprint_outputs' => ['package_manager' => 'apt']],
            'finished_at' => now(),
        ]);

        $run = $runner->advanceForJob($firstJob)->fresh('stepRuns');
        $conditional = $run->stepRuns->where('sequence', 1)->first();
        $runner->advance($run->fresh());

        $this->assertTrue($conditional->condition_result['result']);
        $this->assertSame(AutomationStepRun::QUEUED, $conditional->status);
        $this->assertNotNull($conditional->provisioning_job_id);
        $this->assertSame(2, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());
        $this->assertSame(1, $run->stepRuns()->where('sequence', 1)->whereNotNull('provisioning_job_id')->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.condition_evaluated',
            'auditable_id' => $conditional->id,
        ]);
    }

    public function test_transient_failure_automatically_creates_a_new_immutable_attempt_once(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(firstStepRetryPolicy: [
            'max_attempts' => 2,
            'backoff_seconds' => 0,
        ]);
        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $step = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $firstJob = $step->provisioningJob;
        $firstSnapshotId = $step->request_snapshot_id;
        $firstJob->update([
            'status' => JobStatus::Failed,
            'provider_error_code' => 'RequestException',
            'error' => 'Temporary worker connection failure.',
            'finished_at' => now(),
        ]);

        $run = $runner->advanceForJob($firstJob)->fresh();
        $step = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $secondJob = $step->provisioningJob;

        $this->assertNotSame($firstJob->id, $secondJob->id);
        $this->assertNotSame($firstSnapshotId, $step->request_snapshot_id);
        $this->assertSame(2, $step->attempt_count);
        $this->assertSame(AutomationStepRun::QUEUED, $step->status);
        $this->assertSame(['service_name' => 'apache2'], $step->resolved_inputs);
        $this->assertCount(2, $step->attempts);
        $this->assertSame('transient_worker', $step->attempts->first()->failure_class);
        $this->assertTrue($step->attempts->first()->retryable);
        $this->assertSame($firstSnapshotId, $step->attempts->first()->request_snapshot_id);

        $runner->advanceForJob($firstJob);
        $this->assertSame(2, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.step_retry_scheduled',
            'auditable_id' => $step->id,
        ]);
    }

    public function test_delayed_retry_survives_reentry_without_duplicate_attempts(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(firstStepRetryPolicy: [
            'max_attempts' => 2,
            'backoff_seconds' => 60,
        ]);
        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $step = $run->stepRuns()->firstOrFail();
        $job = $step->provisioningJob;
        $job->update([
            'status' => JobStatus::Failed,
            'provider_error_code' => 'ServiceUnavailable',
            'error' => 'Provider service temporarily unavailable.',
            'finished_at' => now(),
        ]);

        $runner->advanceForJob($job);
        $step->refresh();
        $this->assertSame(AutomationStepRun::RETRY_WAIT, $step->status);
        $this->assertSame(1, $step->attempt_count);
        $this->assertNotNull($step->next_attempt_at);
        $this->assertNull($step->provisioning_job_id);

        $runner->advance($run->fresh());
        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());

        $step->update(['next_attempt_at' => now()->subSecond()]);
        $runner->advance($run->fresh());
        $this->assertSame(2, $step->fresh()->attempt_count);
        $this->assertCount(2, $step->attempts);
        $this->assertSame(2, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());
    }

    public function test_terminal_failure_can_be_retried_manually_within_immutable_policy(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(firstStepRetryPolicy: [
            'max_attempts' => 2,
            'backoff_seconds' => 0,
        ]);
        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $step = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $firstJob = $step->provisioningJob;
        $firstJob->update([
            'status' => JobStatus::Failed,
            'provider_error_code' => 'AutomationStepFailed',
            'error' => 'Ansible task returned a terminal failure.',
            'finished_at' => now(),
        ]);
        $runner->advanceForJob($firstJob);

        $this->assertSame(AutomationRun::FAILED, $run->fresh()->status);
        $this->assertSame('terminal_execution', $step->fresh()->failure_class);

        $this->actingAs($admin)
            ->post(route('workflows.runs.steps.retry', [$run, $step]), [
                'reason' => 'The remote package lock has been cleared.',
            ])
            ->assertRedirect(route('workflows.runs.show', $run));

        $step->refresh();
        $this->assertSame(AutomationRun::RUNNING, $run->fresh()->status);
        $this->assertSame(AutomationStepRun::QUEUED, $step->status);
        $this->assertSame(2, $step->attempt_count);
        $this->assertNotSame($firstJob->id, $step->provisioning_job_id);
        $this->assertCount(2, $step->attempts);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.step_retry_requested',
            'auditable_id' => $step->id,
        ]);
    }

    public function test_worker_output_contract_failure_is_terminal_even_with_retry_capacity(): void
    {
        Queue::fake();
        [$admin, $version, $vm] = $this->fixture(firstStepRetryPolicy: [
            'max_attempts' => 3,
            'backoff_seconds' => 0,
        ]);
        $runner = app(AutomationWorkflowRunner::class);
        $run = $runner->start($version, $vm, ['service_name' => 'apache2'], $admin);
        $step = $run->stepRuns()->firstOrFail();
        $job = $step->provisioningJob;
        $job->update([
            'status' => JobStatus::Failed,
            'provider_error_code' => 'ValidationException',
            'error' => 'Blueprint outputs are missing required fields: package_manager.',
            'finished_at' => now(),
        ]);

        $runner->advanceForJob($job);
        $step->refresh();

        $this->assertSame(AutomationRun::FAILED, $run->fresh()->status);
        $this->assertSame(AutomationStepRun::FAILED, $step->status);
        $this->assertSame('output_contract', $step->failure_class);
        $this->assertFalse($step->retryable);
        $this->assertTrue(app(AutomationWorkflowRunService::class)->canRetry($step));
        $this->assertSame(1, $step->attempt_count);
        $this->assertSame(1, ProvisioningJob::where('virtual_machine_id', $vm->id)->count());
    }

    public function test_recovery_command_enforces_timeout_and_runs_the_retry_policy(): void
    {
        Queue::fake();
        Http::fake(['*/v1/automation/jobs/*/cancel' => Http::response(['cancelled' => true])]);
        [$admin, $version, $vm] = $this->fixture(
            firstStepRetryPolicy: ['max_attempts' => 2, 'backoff_seconds' => 0],
            firstStepTimeout: 30,
        );
        $run = app(AutomationWorkflowRunner::class)->start(
            $version,
            $vm,
            ['service_name' => 'apache2'],
            $admin,
        );
        $step = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $firstJob = $step->provisioningJob;
        $step->attempts()->firstOrFail()->update(['scheduled_at' => now()->subSeconds(31)]);

        $this->artisan('intelliconops:process-workflow-recovery')
            ->expectsOutput('Workflow recovery processed: 0 due retries released, 1 attempts timed out.')
            ->assertSuccessful();

        $step->refresh();
        $this->assertSame(JobStatus::Failed, $firstJob->fresh()->status);
        $this->assertSame('WorkflowStepTimeout', $firstJob->fresh()->provider_error_code);
        $this->assertSame(2, $step->attempt_count);
        $this->assertNotSame($firstJob->id, $step->provisioning_job_id);
        $this->assertSame('timeout', $step->attempts->first()->failure_class);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.step_timed_out',
            'auditable_id' => $step->id,
        ]);
        app(CloudWorker::class)->execute($firstJob->fresh());
        $this->assertSame(JobStatus::Failed, $firstJob->fresh()->status);
        $this->assertSame('WorkflowStepTimeout', $firstJob->fresh()->provider_error_code);
        Http::assertSent(fn ($request) => str_ends_with(
            $request->url(),
            "/v1/automation/jobs/{$firstJob->id}/cancel",
        ));
    }

    private function additionalVm(User $admin, VirtualMachine $seed, string $name, string $privateIp): VirtualMachine
    {
        return VirtualMachine::create([
            'vm_group_id' => $seed->group->id,
            'cloud_account_id' => $seed->cloud_account_id,
            'owner_user_id' => $admin->id,
            'name' => $name,
            'provider' => 'mock',
            'status' => 'running',
            'external_id' => 'mock/'.$name,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-workflow-runtime',
            'size' => 'sim-medium',
            'image' => 'mock:image:test:1',
            'os_disk_gb' => 32,
            'private_ip' => $privateIp,
        ]);
    }

    private function messages(ValidationException $exception): string
    {
        return implode(' ', $exception->errors()['automation_workflow_run']);
    }

    /** @return array{User, AutomationWorkflowVersion, VirtualMachine, array<int, BlueprintVersion>} */
    private function fixture(
        bool $fourSteps = false,
        bool $firstStepApproval = false,
        ?array $secondStepCondition = null,
        ?array $firstStepRetryPolicy = null,
        ?int $firstStepTimeout = null,
        array $stepRoles = [],
        array $stepFanOut = [],
    ): array {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $gather = $this->blueprintVersion(
            'runtime-gather-facts',
            $this->schema(['service_name' => ['type' => 'string']], ['service_name']),
            [],
            $this->schema(['package_manager' => ['type' => 'string']], ['package_manager']),
            $admin,
        );
        $install = $this->blueprintVersion(
            'runtime-install-service',
            $this->schema([
                'ensure_state' => ['type' => 'string'],
                'service_name' => ['type' => 'string'],
                'package_manager' => ['type' => 'string'],
            ], ['ensure_state', 'service_name', 'package_manager']),
            ['ensure_state' => 'running'],
            $this->schema(['service_state' => ['type' => 'string']], ['service_state']),
            $admin,
        );
        $blueprints = [$gather, $install];
        if ($fourSteps) {
            $blueprints[] = $this->blueprintVersion(
                'runtime-deploy-content',
                $this->schema([
                    'service_name' => ['type' => 'string'],
                    'service_state' => ['type' => 'string'],
                ], ['service_name', 'service_state']),
                [],
                $this->schema(['deployment_url' => ['type' => 'string']], ['deployment_url']),
                $admin,
            );
            $blueprints[] = $this->blueprintVersion(
                'runtime-verify-content',
                $this->schema(['deployment_url' => ['type' => 'string']], ['deployment_url']),
                [],
                $this->schema([
                    'http_status' => ['type' => 'string'],
                    'content_confirmed' => ['type' => 'boolean'],
                ], ['http_status', 'content_confirmed']),
                $admin,
            );
        }
        $workflow = AutomationWorkflow::create([
            'name' => 'runtime-workflow-'.strtolower((string) str()->ulid()),
            'label' => 'Runtime workflow',
            'version' => 1,
            'status' => 'draft',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        $version = $workflow->versions()->create([
            'version' => 1,
            'status' => AutomationWorkflowVersion::DRAFT,
            'input_schema' => $this->schema(['service_name' => ['type' => 'string']], ['service_name']),
            'definition_checksum' => str_repeat('0', 64),
            'created_by' => $admin->id,
        ]);
        $steps = [
            [
                'blueprint_version_id' => $gather->id,
                'step_key' => 'gather_facts',
                'name' => 'Gather facts',
                'sequence' => 0,
                'input_mapping' => ['service_name' => '{{ workflow.inputs.service_name }}'],
                'approval_required' => $firstStepApproval,
                'retry_policy' => $firstStepRetryPolicy,
                'timeout_seconds' => $firstStepTimeout,
            ],
            [
                'blueprint_version_id' => $install->id,
                'step_key' => 'install_service',
                'name' => 'Install service',
                'sequence' => 1,
                'condition' => $secondStepCondition,
                'input_mapping' => [
                    'service_name' => '{{ workflow.inputs.service_name }}',
                    'package_manager' => '{{ steps.gather_facts.outputs.package_manager }}',
                ],
            ],
        ];
        if ($fourSteps) {
            $steps[] = [
                'blueprint_version_id' => $blueprints[2]->id,
                'step_key' => 'deploy_content',
                'name' => 'Deploy content',
                'sequence' => 2,
                'input_mapping' => [
                    'service_name' => '{{ workflow.inputs.service_name }}',
                    'service_state' => '{{ steps.install_service.outputs.service_state }}',
                ],
            ];
            $steps[] = [
                'blueprint_version_id' => $blueprints[3]->id,
                'step_key' => 'verify_content',
                'name' => 'Verify content',
                'sequence' => 3,
                'input_mapping' => [
                    'deployment_url' => '{{ steps.deploy_content.outputs.deployment_url }}',
                ],
            ];
        }
        foreach ($steps as &$step) {
            $step['target_role'] = $stepRoles[$step['step_key']] ?? null;
            $step['fan_out'] = in_array($step['step_key'], $stepFanOut, true);
        }
        unset($step);
        $version->steps()->createMany($steps);
        $version = app(AutomationWorkflowPublicationService::class)->publish($version, $admin);

        $vm = $this->environment($admin);

        return [$admin, $version, $vm, $blueprints];
    }

    /** @return array{User, AutomationWorkflowVersion, VirtualMachine} */
    private function fanInFixture(): array
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $probe = $this->blueprintVersion(
            'fanin-probe',
            $this->schema(['service_name' => ['type' => 'string']], ['service_name']),
            [],
            $this->schema(['node_id' => ['type' => 'string']], ['node_id']),
            $admin,
        );
        $combine = $this->blueprintVersion(
            'fanin-combine',
            $this->schema(['nodes' => ['type' => 'array']], ['nodes']),
            [],
            $this->schema(['combined' => ['type' => 'string']], ['combined']),
            $admin,
        );

        $workflow = AutomationWorkflow::create([
            'name' => 'fanin-workflow-'.strtolower((string) str()->ulid()),
            'label' => 'Fan-in workflow',
            'version' => 1,
            'status' => 'draft',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        $version = $workflow->versions()->create([
            'version' => 1,
            'status' => AutomationWorkflowVersion::DRAFT,
            'input_schema' => $this->schema(['service_name' => ['type' => 'string']], ['service_name']),
            'definition_checksum' => str_repeat('0', 64),
            'created_by' => $admin->id,
        ]);
        $version->steps()->createMany([
            [
                'blueprint_version_id' => $probe->id,
                'step_key' => 'probe_nodes',
                'name' => 'Probe nodes',
                'sequence' => 0,
                'target_role' => 'web',
                'fan_out' => true,
                'input_mapping' => ['service_name' => '{{ workflow.inputs.service_name }}'],
            ],
            [
                'blueprint_version_id' => $combine->id,
                'step_key' => 'combine_nodes',
                'name' => 'Combine nodes',
                'sequence' => 1,
                'input_mapping' => [],
                'aggregate_inputs' => [
                    'nodes' => ['source' => '{{ steps.probe_nodes.outputs[*].node_id }}'],
                ],
            ],
        ]);
        $version = app(AutomationWorkflowPublicationService::class)->publish($version, $admin);

        return [$admin, $version, $this->environment($admin)];
    }

    /** @return array{User, AutomationWorkflowVersion, VirtualMachine} */
    private function joinFixture(): array
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $probe = $this->blueprintVersion(
            'join-probe',
            $this->schema(['service_name' => ['type' => 'string']], ['service_name']),
            [],
            $this->schema(['node_id' => ['type' => 'string']], ['node_id']),
            $admin,
        );
        $join = $this->blueprintVersion(
            'join-single',
            $this->schema(['service_name' => ['type' => 'string']], ['service_name']),
            [],
            $this->schema(['joined' => ['type' => 'string']], ['joined']),
            $admin,
        );

        $workflow = AutomationWorkflow::create([
            'name' => 'join-workflow-'.strtolower((string) str()->ulid()),
            'label' => 'Join workflow',
            'version' => 1,
            'status' => 'draft',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        $version = $workflow->versions()->create([
            'version' => 1,
            'status' => AutomationWorkflowVersion::DRAFT,
            'input_schema' => $this->schema(['service_name' => ['type' => 'string']], ['service_name']),
            'definition_checksum' => str_repeat('0', 64),
            'created_by' => $admin->id,
        ]);
        $version->steps()->createMany([
            [
                'blueprint_version_id' => $probe->id,
                'step_key' => 'probe_nodes',
                'name' => 'Probe nodes',
                'sequence' => 0,
                'target_role' => 'web',
                'fan_out' => true,
                'input_mapping' => ['service_name' => '{{ workflow.inputs.service_name }}'],
            ],
            [
                'blueprint_version_id' => $join->id,
                'step_key' => 'join_nodes',
                'name' => 'Join nodes',
                'sequence' => 1,
                'target_role' => 'web',
                'join_on' => ['probe_nodes'],
                'input_mapping' => ['service_name' => '{{ workflow.inputs.service_name }}'],
            ],
        ]);
        $version = app(AutomationWorkflowPublicationService::class)->publish($version, $admin);

        return [$admin, $version, $this->environment($admin)];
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
            'slug' => 'workflow-runtime-targets-'.strtolower((string) str()->ulid()),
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
}
