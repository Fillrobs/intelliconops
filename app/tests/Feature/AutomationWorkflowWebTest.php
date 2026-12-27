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
use App\Models\CloudAccount;
use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\AutomationWorkflowRunner;
use App\Services\CloudWorker;
use App\Services\WorkflowDemonstrationService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AutomationWorkflowWebTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_browse_start_and_inspect_a_workflow_run_with_evidence(): void
    {
        $administrator = $this->administrator();
        $virtualMachine = $this->virtualMachine($administrator);
        $this->installLegacyDemonstration('mock', $administrator);
        $workflow = AutomationWorkflow::query()->sole();

        $this->actingAs($administrator)
            ->get(route('workflows.index'))
            ->assertOk()
            ->assertSee('Apache Hello World Demonstration')
            ->assertSee('4 steps');

        $this->actingAs($administrator)
            ->get(route('workflows.show', $workflow))
            ->assertOk()
            ->assertSee('Execution plan')
            ->assertSee('Gather Facts')
            ->assertSee('Install Apache')
            ->assertSee('Deploy Hello World')
            ->assertSee('Verify Website')
            ->assertSee($virtualMachine->name);

        Queue::fake();
        $response = $this->actingAs($administrator)->post(route('workflows.runs.store', $workflow), [
            'virtual_machine_id' => $virtualMachine->id,
            'workflow_inputs' => [],
        ]);

        $run = AutomationRun::query()->sole();
        $response->assertRedirect(route('workflows.runs.show', $run));
        $this->assertCount(4, $run->stepRuns);
        $this->assertNotNull($run->stepRuns->first()->provisioning_job_id);
        $job = $run->stepRuns->first()->provisioningJob;
        $jobFromWorkflowUrl = route('jobs.show', [
            'job' => $job,
            'workflow_run' => $run->id,
        ]);

        $this->actingAs($administrator)
            ->get(route('workflows.runs.show', $run))
            ->assertOk()
            ->assertSee('Workflow Run')
            ->assertSee('Run #'.$run->id)
            ->assertSee('Resolved inputs')
            ->assertSee('Request snapshot')
            ->assertSee('View job')
            ->assertSee($jobFromWorkflowUrl, false)
            ->assertSee('0 of 4 steps completed')
            ->assertDontSee('@if($skippedSteps)', false);

        $this->actingAs($administrator)
            ->get($jobFromWorkflowUrl)
            ->assertOk()
            ->assertSee('Return to Workflow Run #'.$run->id)
            ->assertSee(route('workflows.runs.show', $run), false);
        $this->actingAs($administrator)
            ->get(route('jobs.show', $job))
            ->assertOk()
            ->assertDontSee('Return to Workflow Run');

        $this->actingAs($administrator)
            ->getJson(route('workflows.runs.status', $run))
            ->assertOk()
            ->assertJsonPath('id', $run->id)
            ->assertJsonPath('status', AutomationRun::RUNNING)
            ->assertJsonCount(4, 'steps');

        $this->completeRun($run);
        $run->refresh();
        $this->assertSame(AutomationRun::SUCCEEDED, $run->status);

        $this->actingAs($administrator)
            ->get(route('workflows.runs.show', $run))
            ->assertOk()
            ->assertSee('Workflow completed and output contracts passed')
            ->assertSee('HTTP 200')
            ->assertSee('Hello World confirmed')
            ->assertSee('Verification passed')
            ->assertSee('output_contract')
            ->assertSee('View job');
    }

    public function test_workflow_run_visibility_is_scoped_to_the_target_vm_group(): void
    {
        $administrator = $this->administrator();
        $virtualMachine = $this->virtualMachine($administrator);
        $version = $this->installLegacyDemonstration('mock', $administrator);
        Queue::fake();
        $run = app(AutomationWorkflowRunner::class)->start($version, $virtualMachine, [], $administrator);
        $outsider = User::factory()->create([
            'role_id' => Role::where('name', 'vm_viewer')->value('id'),
        ]);

        $this->actingAs($outsider)
            ->get(route('workflows.runs.show', $run))
            ->assertForbidden();
        $this->actingAs($outsider)
            ->getJson(route('workflows.runs.status', $run))
            ->assertForbidden();
        $this->actingAs($outsider)
            ->get(route('workflows.index'))
            ->assertOk()
            ->assertDontSee('Run #'.$run->id);
    }

    public function test_authorized_approver_can_approve_a_paused_step_from_the_workflow_timeline(): void
    {
        [$administrator, $manager, $virtualMachine, $run, $step] = $this->pausedRunAtInstallStep();
        $job = $step->provisioningJob;

        $notification = Notification::query()
            ->where('user_id', $administrator->id)
            ->where('type', 'approval.required')
            ->sole();
        $this->assertSame(route('workflows.runs.show', $run), $notification->action_url);
        $this->assertSame($run->id, $notification->context['automation_run_id']);

        $this->actingAs($administrator)
            ->get(route('workflows.runs.show', $run))
            ->assertOk()
            ->assertSee('Approval required for step 2')
            ->assertSee('Approve and resume')
            ->assertSee('Reject and stop');
        $this->actingAs($manager)
            ->get(route('workflows.runs.show', $run))
            ->assertOk()
            ->assertSee('An authorized approver has been notified')
            ->assertDontSee('Approve and resume');
        $this->actingAs($manager)
            ->post(route('workflows.runs.steps.approve', [$run, $step]))
            ->assertForbidden();

        $this->actingAs($administrator)
            ->post(route('workflows.runs.steps.approve', [$run, $step]))
            ->assertRedirect(route('workflows.runs.show', $run))
            ->assertSessionHas('success', 'Step 2 approved. Workflow execution has resumed.');

        $this->assertSame(JobStatus::Queued, $job->fresh()->status);
        $this->assertSame(AutomationRun::RUNNING, $run->fresh()->status);
        $this->assertSame('queued', $step->fresh()->status);
        $this->assertSame($administrator->id, $job->fresh()->approved_by);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $manager->id,
            'type' => 'workflow.approval.approved',
            'level' => 'success',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.step_approved',
            'auditable_id' => $step->id,
        ]);
        Queue::assertPushed(
            ManageVirtualMachine::class,
            fn (ManageVirtualMachine $queued) => $queued->provisioningJobId === $job->id,
        );
        $this->assertSame('running', $virtualMachine->fresh()->status);

        $this->actingAs($administrator)
            ->post(route('workflows.runs.steps.approve', [$run, $step]))
            ->assertConflict();
    }

    public function test_authorized_approver_can_reject_a_step_without_changing_the_existing_vm_state(): void
    {
        [$administrator, $manager, $virtualMachine, $run, $step] = $this->pausedRunAtInstallStep();
        $job = $step->provisioningJob;

        $this->actingAs($administrator)
            ->post(route('jobs.reject', $job), [
                'reason' => 'Maintenance window has closed.',
            ])
            ->assertRedirect(route('workflows.runs.show', $run))
            ->assertSessionHas('success', 'Workflow step rejected and the Workflow stopped.');

        $this->assertSame(JobStatus::Rejected, $job->fresh()->status);
        $this->assertSame(AutomationRun::FAILED, $run->fresh()->status);
        $this->assertSame('failed', $step->fresh()->status);
        $this->assertSame('Maintenance window has closed.', $run->fresh()->error);
        $this->assertSame('running', $virtualMachine->fresh()->status);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $manager->id,
            'type' => 'workflow.approval.rejected',
            'level' => 'error',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.step_rejected',
            'auditable_id' => $step->id,
        ]);

        $this->actingAs($manager)
            ->get(route('workflows.runs.show', $run))
            ->assertOk()
            ->assertSee('Maintenance window has closed.')
            ->assertSee('Decision by')
            ->assertSee($administrator->name);
    }

    public function test_operator_can_cancel_a_workflow_without_changing_the_existing_vm_state(): void
    {
        $administrator = $this->administrator();
        $virtualMachine = $this->virtualMachine($administrator);
        $version = $this->installLegacyDemonstration('mock', $administrator);
        Queue::fake();
        Http::fake(['*/v1/automation/jobs/*/cancel' => Http::response(['cancelled' => true])]);
        $run = app(AutomationWorkflowRunner::class)->start($version, $virtualMachine, [], $administrator);
        $activeStep = $run->stepRuns()->where('sequence', 0)->firstOrFail();
        $job = $activeStep->provisioningJob;

        $this->actingAs($administrator)
            ->post(route('workflows.runs.cancel', $run), ['reason' => 'Maintenance window closed.'])
            ->assertRedirect(route('workflows.runs.show', $run))
            ->assertSessionHas('success', 'Workflow run cancelled.');

        $this->assertSame(AutomationRun::CANCELLED, $run->fresh()->status);
        $this->assertSame(JobStatus::Cancelled, $job->fresh()->status);
        $this->assertSame('running', $virtualMachine->fresh()->status);
        $this->assertSame(
            [AutomationStepRun::CANCELLED],
            $run->stepRuns()->pluck('status')->unique()->values()->all(),
        );
        $this->assertSame('cancelled', $activeStep->attempts()->firstOrFail()->failure_class);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.run_cancelled',
            'auditable_id' => $run->id,
        ]);
        Http::assertSent(fn (Request $request) => str_ends_with(
            $request->url(),
            "/v1/automation/jobs/{$job->id}/cancel",
        ));
    }

    public function test_offline_wireguard_path_is_badged_and_blocks_workflow_execution(): void
    {
        $administrator = $this->administrator();
        $account = $this->wireGuardAccount($administrator);
        $virtualMachine = $this->cloudVirtualMachine($administrator, $account);
        $this->installLegacyDemonstration('azure', $administrator);
        $workflow = AutomationWorkflow::query()->sole();
        Http::fake([
            '*/v1/wireguard/status' => Http::response([
                'success' => true,
                'stdout' => $this->wireGuardStatus(includeHandshake: false),
            ]),
        ]);

        $this->actingAs($administrator)
            ->get(route('workflows.index'))
            ->assertOk()
            ->assertSee('Automation path offline');

        $this->actingAs($administrator)
            ->get(route('workflows.show', $workflow))
            ->assertOk()
            ->assertSee('Workflow execution is currently unavailable')
            ->assertSee('No recent WireGuard handshake was reported')
            ->assertSee('1 otherwise eligible target is hidden')
            ->assertDontSee('<option value="'.$virtualMachine->id.'"', false);

        $this->actingAs($administrator)
            ->post(route('workflows.runs.store', $workflow), [
                'virtual_machine_id' => $virtualMachine->id,
                'workflow_inputs' => [],
            ])
            ->assertSessionHasErrors('automation_workflow_run');

        $this->assertDatabaseEmpty('automation_runs');
        $this->assertDatabaseEmpty('provisioning_jobs');
    }

    public function test_recent_wireguard_handshake_shows_online_badge_and_eligible_target(): void
    {
        $administrator = $this->administrator();
        $account = $this->wireGuardAccount($administrator);
        $virtualMachine = $this->cloudVirtualMachine($administrator, $account);
        $this->installLegacyDemonstration('azure', $administrator);
        $workflow = AutomationWorkflow::query()->sole();
        Http::fake([
            '*/v1/wireguard/status' => Http::response([
                'success' => true,
                'stdout' => $this->wireGuardStatus(includeHandshake: true),
            ]),
        ]);
        $queries = collect();
        DB::listen(function (QueryExecuted $query) use ($queries): void {
            $queries->push($query);
        });

        $this->actingAs($administrator)
            ->get(route('workflows.show', $workflow))
            ->assertOk()
            ->assertSee('Automation path online')
            ->assertSee($virtualMachine->name)
            ->assertSee('<option value="'.$virtualMachine->id.'"', false)
            ->assertDontSee('Workflow execution is currently unavailable');

        $targetQuery = $queries->first(fn (QueryExecuted $query) => str_contains(
            $query->sql,
            'from "virtual_machines"',
        ) && str_contains($query->sql, '"private_ip" is not null'));
        $this->assertNotNull($targetQuery);
        $this->assertNotContains('', $targetQuery->bindings);
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
    }

    private function installLegacyDemonstration(string $provider, User $administrator): AutomationWorkflowVersion
    {
        $demo = app(WorkflowDemonstrationService::class);
        $draft = $demo->install($provider, $administrator);
        // These existing workflow tests exercise pre-adoption compatibility.
        Blueprint::whereIn('id', $draft->steps->pluck('blueprintVersion.blueprint_id'))->update(['catalogue_review_required' => false]);

        return $demo->install($provider, $administrator);
    }

    private function virtualMachine(User $administrator): VirtualMachine
    {
        $account = CloudAccount::create([
            'name' => 'Browser Workflow simulator',
            'provider' => 'mock',
            'enabled' => true,
            'credentials' => [],
            'created_by' => $administrator->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Browser Workflow targets',
            'slug' => 'browser-workflow-targets',
            'owner_user_id' => $administrator->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-browser-workflow',
        ]);
        $group->members()->attach($administrator, ['role' => GroupRole::Owner->value]);

        return VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $administrator->id,
            'name' => 'workflow-browser-01',
            'provider' => 'mock',
            'status' => 'running',
            'external_id' => 'mock/workflow-browser-01',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-browser-workflow',
            'size' => 'sim-medium',
            'image' => 'mock:ubuntu:24.04',
            'os_disk_gb' => 32,
            'private_ip' => '192.0.2.81',
        ]);
    }

    private function wireGuardAccount(User $administrator): CloudAccount
    {
        return CloudAccount::create([
            'name' => 'Azure Workflow connectivity',
            'provider' => 'azure',
            'enabled' => true,
            'credentials' => [],
            'settings' => [
                'connectivity_mode' => 'digital-ocean',
                'connectivity_state' => [
                    'provisioned' => true,
                    'host_wg_config' => "[Peer]\nPublicKey = azure-router-public-key=\nEndpoint = 203.0.113.10:51820\n",
                ],
            ],
            'created_by' => $administrator->id,
        ]);
    }

    private function cloudVirtualMachine(User $administrator, CloudAccount $account): VirtualMachine
    {
        $group = VmGroup::create([
            'name' => 'Azure Workflow targets',
            'slug' => 'azure-workflow-targets',
            'owner_user_id' => $administrator->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-azure-workflow',
        ]);
        $group->members()->attach($administrator, ['role' => GroupRole::Owner->value]);

        return VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $administrator->id,
            'name' => 'azure-workflow-01',
            'provider' => 'azure',
            'status' => 'running',
            'external_id' => '/subscriptions/test/resourceGroups/rg-azure-workflow/providers/Microsoft.Compute/virtualMachines/azure-workflow-01',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-azure-workflow',
            'size' => 'Standard_B1s',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'os_disk_gb' => 32,
            'private_ip' => '10.0.0.20',
        ]);
    }

    private function wireGuardStatus(bool $includeHandshake): string
    {
        return implode("\n", array_filter([
            'interface: wg14',
            '  public key: worker-public-key=',
            'peer: azure-router-public-key=',
            '  endpoint: 203.0.113.10:51820',
            '  allowed ips: 10.0.0.0/16, 10.99.0.2/32',
            $includeHandshake ? '  latest handshake: 1 minute, 54 seconds ago' : null,
            '  persistent keepalive: every 25 seconds',
        ]));
    }

    private function completeRun(AutomationRun $run): void
    {
        $this->fakeWorkerResponses();

        foreach (range(0, 3) as $sequence) {
            $step = $run->stepRuns()->where('sequence', $sequence)->firstOrFail();
            $job = $step->provisioningJob()->firstOrFail();
            $this->assertSame(JobStatus::Queued, $job->status);
            (new ManageVirtualMachine($job->id))->handle(
                app(CloudWorker::class),
                app(AutomationWorkflowRunner::class),
            );
        }
    }

    /** @return array{User, User, VirtualMachine, AutomationRun, AutomationStepRun} */
    private function pausedRunAtInstallStep(): array
    {
        Mail::fake();
        Queue::fake();
        $administrator = $this->administrator();
        $virtualMachine = $this->virtualMachine($administrator);
        $version = $this->installLegacyDemonstration('mock', $administrator);
        $managerRole = Role::create([
            'name' => 'browser_workflow_manager',
            'label' => 'Browser Workflow manager',
            'permissions' => ['virtual_machines.manage', 'jobs.view'],
        ]);
        $manager = User::factory()->create(['role_id' => $managerRole->id]);
        $virtualMachine->group->members()->attach($manager, ['role' => GroupRole::Member->value]);
        $virtualMachine->update(['owner_user_id' => $manager->id]);
        $run = app(AutomationWorkflowRunner::class)->start($version, $virtualMachine->fresh(), [], $manager);

        $this->fakeWorkerResponses();
        $firstJob = $run->stepRuns()->where('sequence', 0)->firstOrFail()->provisioningJob;
        (new ManageVirtualMachine($firstJob->id))->handle(
            app(CloudWorker::class),
            app(AutomationWorkflowRunner::class),
        );
        $step = $run->stepRuns()->where('sequence', 1)->firstOrFail();
        $this->assertSame('waiting_approval', $step->status);
        $this->assertSame(JobStatus::PendingApproval, $step->provisioningJob->status);
        $this->assertSame(AutomationRun::WAITING_APPROVAL, $run->fresh()->status);

        return [$administrator, $manager, $virtualMachine, $run->fresh(), $step];
    }

    private function fakeWorkerResponses(): void
    {
        Http::fake(function (Request $request) {
            if (! str_ends_with($request->url(), '/v1/automation/execute')) {
                return Http::response(['ok' => true], 200);
            }

            return Http::response(match ($request['step']['key']) {
                'gather_linux_facts' => $this->workerResponse([
                    'operating_system' => 'Ubuntu 24.04',
                    'package_manager' => 'apt',
                ]),
                'install_apache' => $this->workerResponse([
                    'package_manager' => 'apt',
                    'service_name' => 'apache2',
                    'service_state' => 'running',
                ], changed: true),
                'deploy_hello_world' => $this->workerResponse([
                    'deployment_path' => '/var/www/html/index.html',
                    'expected_content' => 'Hello World confirmed',
                    'path' => '/',
                ], changed: true),
                'verify_website' => $this->workerResponse(details: [
                    'url' => 'http://192.0.2.81:80/',
                    'status' => 200,
                    'http_status' => 200,
                    'content_confirmed' => true,
                ]),
                default => throw new \RuntimeException('Unexpected Workflow demonstration step.'),
            });
        });
    }

    private function workerResponse(
        array $declaredOutputs = [],
        bool $changed = false,
        array $details = [],
    ): array {
        return [
            'ok' => true,
            'changed' => $changed,
            'output' => 'Browser Workflow step completed.',
            'declared_outputs' => $declaredOutputs,
            'details' => $details,
        ];
    }
}
