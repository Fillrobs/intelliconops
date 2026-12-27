<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Jobs\PrepareBlueprintIacPlan;
use App\Models\AutomationRun;
use App\Models\AutomationStepRun;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\RequestSnapshot;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Models\WorkerExecutionGrant;
use App\Services\AutomationWorkflowFailureClassifier;
use App\Services\AutomationWorkflowPublicationService;
use App\Services\AutomationWorkflowRunner;
use App\Services\BlueprintExecutionService;
use App\Services\BlueprintDraftAssistant;
use App\Services\BlueprintMaintenanceService;
use App\Services\BlueprintSourceService;
use App\Services\BlueprintWorkflowValidator;
use App\Services\CloudWorker;
use App\Services\WorkerExecutionGrantService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GovernedBlueprintWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_targeted_execution_captures_independent_azure_and_guest_observations_and_scoped_manifest(): void
    {
        Queue::fake();
        [$blueprint, $requester, $operator, $reviewer, $approver, $vm] = $this->fixture('azure', false);
        $version = $blueprint->requestableVersion();
        Http::fake([
            '*/v1/capabilities/detect-drift' => Http::sequence()
                ->push(['ok' => true, 'identity_verified' => true, 'external_id' => $vm->external_id, 'observed_state' => ['status' => 'running', 'size' => 'Standard_B2s', 'credential' => 'never-retain']])
                ->push(['ok' => true, 'identity_verified' => true, 'external_id' => $vm->external_id, 'observed_state' => ['status' => 'running', 'size' => 'Standard_B2s']]),
            '*/v1/automation/execute' => function (Request $request) {
                $this->assertStringContainsString('/governed/v1/automation/execute', $request->url());
                $grant = WorkerExecutionGrant::query()->where('authority', 'blueprint')->sole();
                $this->assertSame(hash('sha256', $request->body()), $grant->body_checksum);
                $headers = [WorkerExecutionGrantService::HEADER => $request->header(WorkerExecutionGrantService::HEADER)[0], 'Authorization' => 'Bearer '.config('services.intelliconops_worker.token')];
                $this->postJson('/api/internal/worker-grants/consume', [], $headers)->assertOk()->assertJson(['grant_id' => $grant->id, 'consumed' => true]);
                $this->postJson('/api/internal/worker-grants/consume', [], $headers)->assertConflict();

                return Http::response(['ok' => true, 'output' => 'Health check passed.', 'details' => ['http_status' => 200, 'content_confirmed' => true, 'body_preview' => 'never-retain']]);
            },
        ]);

        [$job] = app(BlueprintExecutionService::class)->queue($version, $vm, [], $requester);
        $this->assertSame(JobStatus::PendingRelease, $job->status);
        Queue::assertNothingPushed();
        $this->actingAs($reviewer)->postJson(route('jobs.execution.decision', [$job, 'released']))->assertForbidden();
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$job, 'released']), ['comment' => 'Proceed with verification.'])->assertOk();
        Queue::assertPushed(ManageVirtualMachine::class, 1);

        app(CloudWorker::class)->execute($job->fresh());
        $this->assertSame(JobStatus::Succeeded, $job->fresh()->status);
        $observations = $job->executionObservations()->get();
        $this->assertSame(['before', 'after'], $observations->pluck('phase')->all());
        $this->assertSame('observed', $observations[0]->verification_status);
        $this->assertSame('verified', $observations[1]->verification_status);
        $this->assertSame(200, $observations[1]->payload['health_checks'][0]['observed_http_status']);
        $this->assertStringNotContainsString('never-retain', json_encode($observations, JSON_THROW_ON_ERROR));
        foreach ($observations as $observation) {
            $this->assertSame($observation->payload_checksum, app(BlueprintSourceService::class)->checksum($observation->payload));
        }
        Http::assertSentCount(3);
        $grant = $job->workerExecutionGrants()->sole();
        $this->assertNotNull($grant->consumed_at);
        $this->assertSame(200, $grant->response_status);

        $auditor = $this->user('blueprint_auditor');
        $this->actingAs($auditor)->getJson(route('jobs.evidence', $job))->assertForbidden();
        $vm->group->members()->attach($auditor, ['role' => 'vm_viewer']);
        $manifest = $this->actingAs($auditor)->getJson(route('jobs.evidence.export', $job))->assertOk()
            ->assertJsonPath('blueprint_version_id', $version->id)
            ->assertJsonPath('operator_decision.actor.user_id', $operator->id)
            ->assertJsonPath('observations.1.payload.verification_status', 'verified')->json();
        $checksum = $manifest['manifest_checksum'];
        unset($manifest['manifest_checksum']);
        $this->assertSame($checksum, app(BlueprintSourceService::class)->checksum($manifest));
    }

    public function test_governed_targeted_execution_accepts_open_tofu_and_pauses_for_saved_plan(): void
    {
        Queue::fake();
        $author = $this->user('blueprint_author');
        $reviewer = $this->user('blueprint_reviewer');
        $requester = $this->user('blueprint_operator');
        $operator = $this->user('blueprint_operator');
        $approver = $this->user('blueprint_operational_approver');
        $source = "terraform {}\n";
        $sourceHash = hash('sha256', $source);
        $checksum = hash('sha256', "main.tf\0{$sourceHash}\n");
        $draft = app(BlueprintDraftAssistant::class)->generate(
            'Change an Azure Linux VM through a reviewed OpenTofu target operation.',
            'azure',
            'linux',
        )['draft'];
        $draft['workflow_definition']['steps'][0]['config']['module_source_checksum'] = $checksum;
        $workflow = app(BlueprintWorkflowValidator::class)->validate([
            'version' => 1,
            'steps' => [$draft['workflow_definition']['steps'][0]],
        ]);
        $blueprint = Blueprint::create([
            'name' => 'governed-target-iac', 'label' => 'Governed target IaC', 'category' => 'Operations',
            'version' => '1.0.0', 'status' => 'draft', 'provider' => 'azure',
            'requires_approval' => true,
            'schema' => $draft['schema'], 'defaults' => $draft['defaults'],
            'ui_hints' => $draft['ui_hints'] ?? [], 'output_schema' => $draft['output_schema'] ?? null,
            'workflow_definition' => $workflow,
            'governance_required' => true, 'draft_contributors' => [$author->id], 'last_edited_by' => $author->id,
        ]);
        Http::fake([
            '*/v1/iac/module-source*' => Http::response([
                'module_key' => 'azure/linux_vm',
                'module_version' => '1.0.0',
                'algorithm' => 'sha256-path-file-v1',
                'checksum' => $checksum,
                'files' => [['path' => 'main.tf', 'sha256' => $sourceHash, 'content' => $source]],
            ]),
            '*/v1/capabilities/detect-drift' => Http::response([
                'ok' => true, 'identity_verified' => true, 'external_id' => '/subscriptions/test/resourceGroups/rg-governed/providers/Microsoft.Compute/virtualMachines/target-one',
                'observed_state' => ['status' => 'running'],
            ]),
        ]);
        $this->actingAs($author)->post(route('blueprints.studio.validate', $blueprint))
            ->assertSessionHas('success');
        $blueprint->refresh();
        $this->postJson(route('blueprints.reviews.store', $blueprint), [
            'revision' => $blueprint->revision,
            'bundle_checksum' => $blueprint->bundle_checksum,
        ])->assertCreated();
        $review = $blueprint->changeReviews()->sole();
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), [
            'bundle_checksum' => $review->bundle_checksum,
        ])->assertOk();

        $account = CloudAccount::create(['name' => 'Targeted IaC account', 'provider' => 'azure', 'created_by' => $author->id]);
        $group = VmGroup::create([
            'name' => 'Targeted IaC group', 'slug' => 'targeted-iac-group', 'owner_user_id' => $requester->id,
            'cloud_account_id' => $account->id, 'region' => 'uksouth', 'resource_group_name' => 'rg-governed',
        ]);
        foreach ([$requester, $operator, $reviewer, $approver] as $user) {
            $group->members()->attach($user, ['role' => 'vm_owner']);
        }
        $blueprint->groupAccesses()->create(['vm_group_id' => $group->id, 'allowed_roles' => ['vm_owner']]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id, 'cloud_account_id' => $account->id, 'owner_user_id' => $requester->id,
            'name' => 'target-one', 'provider' => 'azure', 'status' => 'running',
            'external_id' => '/subscriptions/test/resourceGroups/rg-governed/providers/Microsoft.Compute/virtualMachines/target-one',
            'region' => 'uksouth', 'resource_group_name' => 'rg-governed', 'size' => 'Standard_B2s',
            'image' => 'ubuntu-24.04', 'os_disk_gb' => 32, 'private_ip' => '192.0.2.31',
        ]);

        [$job] = app(BlueprintExecutionService::class)->queue($blueprint->fresh()->requestableVersion(), $vm, [
            'name' => 'dev-target-01',
            'subnet_id' => '/subscriptions/test/resourceGroups/rg-governed/providers/Microsoft.Network/virtualNetworks/vnet/subnets/default',
            'environment' => 'development',
            'service' => 'target',
            'owner' => 'operations',
            'cost_centre' => 'engineering',
        ], $requester);
        $this->assertSame(JobStatus::PendingApproval, $job->status);
        $this->actingAs($approver)->post(route('jobs.approve', $job), [
            'comment' => 'Approve the exact targeted infrastructure request.',
        ])->assertRedirect();
        $this->assertSame(JobStatus::PendingRelease, $job->fresh()->status);
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$job, 'released']))
            ->assertOk();
        app(CloudWorker::class)->execute($job->fresh());

        $this->assertSame(JobStatus::Running, $job->fresh()->status);
        Queue::assertPushed(
            PrepareBlueprintIacPlan::class,
            fn (PrepareBlueprintIacPlan $queued) => $queued->workflowStepId === $job->workflowRun->steps()->sole()->id,
        );
    }

    public function test_revocation_cancels_unstarted_jobs_and_blocks_an_issued_but_unclaimed_grant(): void
    {
        Queue::fake();
        [$blueprint, $requester, $operator, $reviewer, , $vm] = $this->fixture('mock', false);
        $version = $blueprint->requestableVersion();
        $second = $vm->replicate(['name', 'external_id', 'private_ip']);
        $second->fill(['name' => 'revoked-target', 'external_id' => 'mock/revoked-target', 'private_ip' => '192.0.2.90'])->save();
        [$job] = app(BlueprintExecutionService::class)->queue($version, $vm, [], $requester);
        [$queued] = app(BlueprintExecutionService::class)->queue($version, $second, [], $requester);
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$job, 'released']))->assertOk();
        $this->postJson(route('jobs.execution.decision', [$queued, 'released']))->assertOk();
        $revoker = $this->user('blueprint_revoker');
        $data = ['bundle_checksum' => $version->bundle_checksum, 'reason' => 'Rollback approval after incident review.'];
        $this->actingAs($reviewer)->postJson(route('blueprints.versions.revoke', [$blueprint, $version]), $data)->assertForbidden();

        Http::fake(['*/v1/automation/execute' => function (Request $request) use ($blueprint, $version, $revoker, $queued, $data) {
            $grant = WorkerExecutionGrant::where('authority', 'blueprint')->sole();
            $this->actingAs($revoker)->postJson(route('blueprints.versions.revoke', [$blueprint, $version]), $data)->assertOk()->assertJsonPath('status', 'revoked');
            $this->assertSame(JobStatus::Cancelled, $queued->fresh()->status);
            $headers = [WorkerExecutionGrantService::HEADER => $request->header(WorkerExecutionGrantService::HEADER)[0], 'Authorization' => 'Bearer '.config('services.intelliconops_worker.token')];
            $this->postJson('/api/internal/worker-grants/consume', [], $headers)->assertConflict();
            $this->assertNull($grant->fresh()->consumed_at);

            return Http::response(['detail' => 'Grant revoked'], 409);
        }]);
        app(CloudWorker::class)->execute($job->fresh());
        $this->assertSame(JobStatus::Failed, $job->fresh()->status);
        $this->assertNull($blueprint->fresh()->requestableVersion());
        $this->assertDatabaseHas('blueprint_change_decisions', ['blueprint_change_review_id' => $version->approved_review_id, 'decision' => 'revoked', 'actor_id' => $revoker->id, 'comment' => $data['reason']]);
        $this->assertSame($version->bundle_checksum, $version->fresh()->bundle_checksum);
        $this->postJson(route('blueprints.versions.revoke', [$blueprint, $version]), $data)->assertConflict();
    }

    public function test_expired_release_and_short_lived_grant_cannot_be_used(): void
    {
        Queue::fake();
        [$blueprint, $requester, $operator, , , $vm] = $this->fixture('mock', false);
        [$job] = app(BlueprintExecutionService::class)->queue($blueprint->requestableVersion(), $vm, [], $requester);
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$job, 'released']))->assertOk();
        $this->assertNotNull($job->fresh()->executionDecision->expires_at);
        [$grant, $token] = app(WorkerExecutionGrantService::class)->issue('/v1/automation/execute', '{}', null);
        $headers = [WorkerExecutionGrantService::HEADER => $token, 'Authorization' => 'Bearer '.config('services.intelliconops_worker.token')];
        $this->postJson('/api/internal/worker-grants/consume', [], [...$headers, 'Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->travel(61)->seconds();
        $this->postJson('/api/internal/worker-grants/consume', [], $headers)->assertForbidden();
        $this->assertNull($grant->fresh()->consumed_at);
        $this->travel((int) config('governance.release_ttl_minutes') + 1)->minutes();
        Http::fake();
        app(CloudWorker::class)->execute($job->fresh());
        Http::assertNothingSent();
        $this->assertSame(JobStatus::Failed, $job->fresh()->status);
        $this->assertSame(0, $job->workerExecutionGrants()->count());
        $this->travelBack();
    }

    public function test_database_protects_execution_decisions_observations_and_worker_grant_history(): void
    {
        Queue::fake();
        [$blueprint, $requester, $operator, , , $vm] = $this->fixture('mock', false);
        [$job] = app(BlueprintExecutionService::class)->queue($blueprint->requestableVersion(), $vm, [], $requester);
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$job, 'released']))->assertOk();
        $decision = $job->fresh()->executionDecision;
        $snapshot = $job->requestSnapshot;
        $checksum = app(BlueprintSourceService::class)->checksum(['status' => 'observed']);
        $observation = $job->executionObservations()->create([
            'blueprint_execution_decision_id' => $decision->id,
            'phase' => 'before',
            'verification_status' => 'observed',
            'payload' => ['status' => 'observed'],
            'payload_checksum' => $checksum,
            'observed_at' => now(),
        ]);
        $operational = $job->operationalDecisions()->create([
            'actor_id' => $operator->id,
            'actor_snapshot' => ['user_id' => $operator->id, 'name' => $operator->name],
            'subject_type' => 'request',
            'subject_reference' => (string) $job->id,
            'request_checksum' => $decision->request_checksum,
            'decision' => 'approved',
        ]);
        $grant = $job->workerExecutionGrants()->create([
            'id' => (string) str()->uuid(),
            'blueprint_version_id' => $decision->blueprint_version_id,
            'blueprint_execution_decision_id' => $decision->id,
            'endpoint' => '/governed/v1/automation/execute',
            'authority' => 'blueprint',
            'body_checksum' => hash('sha256', '{}'),
            'claims' => ['v' => 1, 'jti' => 'database-protection-test'],
            'expires_at' => now()->addMinute(),
        ]);

        $claimedAt = now();
        $this->assertSame(1, DB::table('worker_execution_grants')->where('id', $grant->id)->update([
            'consumed_at' => $claimedAt,
            'updated_at' => $claimedAt,
        ]));
        $respondedAt = now();
        $this->assertSame(1, DB::table('worker_execution_grants')->where('id', $grant->id)->update([
            'response_received_at' => $respondedAt,
            'response_status' => 200,
            'updated_at' => $respondedAt,
        ]));

        foreach ([
            fn () => DB::table('blueprint_execution_decisions')->where('id', $decision->id)->update(['comment' => 'Rewritten release']),
            fn () => DB::table('blueprint_execution_decisions')->where('id', $decision->id)->delete(),
            fn () => DB::table('blueprint_execution_observations')->where('id', $observation->id)->update(['verification_status' => 'verified']),
            fn () => DB::table('blueprint_execution_observations')->where('id', $observation->id)->delete(),
            fn () => DB::table('blueprint_operational_decisions')->where('id', $operational->id)->update(['decision' => 'declined']),
            fn () => DB::table('blueprint_operational_decisions')->where('id', $operational->id)->delete(),
            fn () => DB::table('worker_execution_grants')->where('id', $grant->id)->update(['body_checksum' => str_repeat('0', 64)]),
            fn () => DB::table('worker_execution_grants')->where('id', $grant->id)->update(['consumed_at' => now()->addSecond()]),
            fn () => DB::table('worker_execution_grants')->where('id', $grant->id)->delete(),
            fn () => DB::table('request_snapshots')->where('id', $snapshot->id)->update(['request_params' => []]),
            fn () => DB::table('request_snapshots')->where('id', $snapshot->id)->delete(),
        ] as $mutation) {
            $this->assertDatabaseMutationRejected($mutation);
        }

        $this->assertDatabaseHas('blueprint_execution_decisions', ['id' => $decision->id, 'decision' => 'released']);
        $this->assertDatabaseHas('blueprint_execution_observations', ['id' => $observation->id, 'verification_status' => 'observed']);
        $this->assertDatabaseHas('blueprint_operational_decisions', ['id' => $operational->id, 'decision' => 'approved']);
        $this->assertDatabaseHas('worker_execution_grants', ['id' => $grant->id, 'response_status' => 200]);
        $this->assertDatabaseHas('request_snapshots', ['id' => $snapshot->id, 'blueprint_version_id' => $decision->blueprint_version_id]);
    }

    public function test_unknown_worker_outcome_stops_a_governed_step_even_with_retry_and_continue_policy(): void
    {
        Queue::fake();
        [$blueprint, $requester, $operator, , , $vm] = $this->fixture('mock', false, retries: 1, onFailure: 'continue');
        [$job] = app(BlueprintExecutionService::class)->queue($blueprint->requestableVersion(), $vm, [], $requester);
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$job, 'released']))->assertOk();
        Http::fake(['*/v1/automation/execute' => function (Request $request) {
            app(WorkerExecutionGrantService::class)->consume($request->header(WorkerExecutionGrantService::HEADER)[0]);
            throw new ConnectionException('Simulated response lost after claim');
        }]);
        app(CloudWorker::class)->execute($job->fresh());
        $this->assertSame(JobStatus::Failed, $job->fresh()->status);
        $grant = $job->workerExecutionGrants()->sole();
        $this->assertNotNull($grant->consumed_at);
        $this->assertNull($grant->response_received_at);
        $this->assertStringContainsString('Reconcile the target', $job->fresh()->error);
        $classification = app(AutomationWorkflowFailureClassifier::class)->classify($job->fresh());
        $this->assertSame('unknown_worker_outcome', $classification['class']);
        $this->assertFalse($classification['retryable']);
    }

    public function test_maintenance_uses_original_approved_version_and_decline_does_not_change_vm(): void
    {
        Queue::fake();
        [$blueprint, $requester, $operator, , , $vm] = $this->fixture('mock', false);
        $version = $blueprint->requestableVersion();
        $vm->update(['blueprint_id' => $blueprint->id]);
        $create = ProvisioningJob::create(['virtual_machine_id' => $vm->id, 'requested_by' => $requester->id, 'action' => 'create', 'status' => JobStatus::Succeeded]);
        RequestSnapshot::create(['provisioning_job_id' => $create->id, 'virtual_machine_id' => $vm->id, 'blueprint_id' => $blueprint->id,
            'blueprint_version' => $version->version, 'blueprint_version_id' => $version->id, 'bundle_checksum' => $version->bundle_checksum,
            'request_params' => ['blueprint_inputs' => []], 'requested_by' => $requester->id]);
        $service = app(BlueprintMaintenanceService::class);
        $this->assertCount(1, $service->availableActions($vm->fresh()));
        [$job] = $service->queue($vm->fresh(), 'verify_service', $requester);
        $this->assertSame(JobStatus::PendingRelease, $job->status);
        $this->assertSame($version->id, $job->requestSnapshot->blueprint_version_id);
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$job, 'declined']))->assertOk();
        $this->assertSame(JobStatus::Rejected, $job->fresh()->status);
        $this->assertSame('running', $vm->fresh()->status);
        Queue::assertNothingPushed();

        [$second] = $service->queue($vm->fresh(), 'verify_service', $requester);
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$second, 'released']))->assertOk();
        Http::fake(['*/v1/automation/execute' => function (Request $request) {
            app(WorkerExecutionGrantService::class)->consume($request->header(WorkerExecutionGrantService::HEADER)[0]);

            return Http::response(['ok' => true, 'details' => ['http_status' => 200]]);
        }]);
        app(CloudWorker::class)->execute($second->fresh());
        $this->assertSame(JobStatus::Succeeded, $second->fresh()->status);
        $after = $second->executionObservations()->where('phase', 'after')->firstOrFail();
        $this->assertSame('inconclusive', $after->verification_status);
        $this->assertSame('verified', $after->payload['health_checks'][0]['status']);
    }

    public function test_fanout_waits_for_individual_approval_and_release_and_decline_stops_remaining_work(): void
    {
        Queue::fake();
        [$blueprint, $requester, $operator, , $approver, $vm] = $this->fixture('mock', true);
        $second = $vm->replicate(['external_id', 'private_ip', 'name']);
        $second->fill(['name' => 'target-two', 'external_id' => 'mock/target-two', 'private_ip' => '192.0.2.21'])->save();
        $admin = $this->user('administrator');
        $workflow = AutomationWorkflow::create(['name' => 'governed-fanout', 'label' => 'Governed fanout', 'version' => 1, 'status' => 'draft', 'created_by' => $admin->id]);
        $version = $workflow->versions()->create(['version' => 1, 'status' => AutomationWorkflowVersion::DRAFT, 'input_schema' => $this->schema(), 'definition_checksum' => str_repeat('0', 64), 'created_by' => $admin->id]);
        $version->steps()->create(['blueprint_version_id' => $blueprint->requestableVersion()->id, 'step_key' => 'check_nodes', 'name' => 'Check nodes', 'sequence' => 0, 'input_mapping' => [], 'target_role' => 'web', 'fan_out' => true, 'approval_required' => true]);
        $version = app(AutomationWorkflowPublicationService::class)->publish($version, $admin);
        $run = app(AutomationWorkflowRunner::class)->start($version, $vm, [], $requester, ['web' => [$vm->id, $second->id]]);
        $children = $run->stepRuns()->whereNotNull('parent_step_run_id')->get();
        $this->assertCount(2, $children);
        foreach ($children as $child) {
            $this->assertSame(JobStatus::PendingApproval, $child->provisioningJob->status);
            $this->actingAs($approver)->post(route('jobs.approve', $child->provisioningJob), ['comment' => 'Approve this exact target.'])->assertRedirect();
            $this->assertSame(JobStatus::PendingRelease, $child->provisioningJob->fresh()->status);
            $this->assertSame(AutomationStepRun::WAITING_RELEASE, $child->fresh()->status);
            $this->assertDatabaseHas('blueprint_operational_decisions', ['provisioning_job_id' => $child->provisioning_job_id, 'actor_id' => $approver->id, 'decision' => 'approved', 'comment' => 'Approve this exact target.']);
        }
        Queue::assertNotPushed(ManageVirtualMachine::class);
        $this->actingAs($operator)->get(route('workflows.runs.show', $run))->assertOk();
        $firstJob = $children[0]->provisioningJob;
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$firstJob, 'released']))->assertOk();
        $this->assertSame(JobStatus::Queued, $firstJob->fresh()->status);
        Queue::assertPushed(ManageVirtualMachine::class, fn ($queued) => $queued->provisioningJobId === $firstJob->id);
        $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$children[1]->provisioningJob, 'declined']))->assertOk();
        $this->assertSame(AutomationRun::FAILED, $run->fresh()->status);
        $this->assertSame(JobStatus::Cancelled, $firstJob->fresh()->status);
        $this->assertSame('running', $second->fresh()->status);
    }

    private function fixture(string $provider, bool $requiresApproval, int $retries = 0, string $onFailure = 'fail'): array
    {
        $author = $this->user('blueprint_author');
        $reviewer = $this->user('blueprint_reviewer');
        $requester = $this->user('blueprint_operator');
        $operator = $this->user('blueprint_operator');
        $approver = $this->user('blueprint_operational_approver');
        $workflow = app(BlueprintWorkflowValidator::class)->validate(['version' => 1, 'steps' => [[
            'key' => 'check_service', 'name' => 'Check service', 'type' => 'health_check', 'depends_on' => [], 'timeout_seconds' => 30,
            'retries' => $retries, 'on_failure' => $onFailure, 'config' => ['path' => '/', 'port' => 80, 'expected_status' => 200],
        ]]]);
        $blueprint = Blueprint::create(['name' => 'governed-component', 'label' => 'Governed component', 'category' => 'Operations', 'provider' => $provider,
            'version' => '1.0.0', 'status' => 'draft', 'requires_approval' => $requiresApproval, 'schema' => $this->schema(), 'defaults' => [],
            'workflow_definition' => $workflow, 'maintenance_actions' => [['key' => 'verify_service', 'label' => 'Verify service', 'workflow_definition' => $workflow, 'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($workflow)]],
            'governance_required' => true, 'draft_contributors' => [$author->id], 'last_edited_by' => $author->id]);
        Http::fake(['*/v1/automation/validate' => Http::response(['ok' => true, 'checks' => [['key' => 'check_service', 'status' => 'pass', 'message' => 'Accepted']]])]);
        $this->actingAs($author)->post(route('blueprints.studio.validate', $blueprint))->assertSessionHas('success');
        $blueprint->refresh();
        $this->postJson(route('blueprints.reviews.store', $blueprint), ['revision' => $blueprint->revision, 'bundle_checksum' => $blueprint->bundle_checksum])->assertCreated();
        $review = $blueprint->changeReviews()->firstOrFail();
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $review->bundle_checksum])->assertOk();
        $account = CloudAccount::create(['name' => 'Governance test account', 'provider' => $provider, 'created_by' => $author->id]);
        $group = VmGroup::create(['name' => 'Governed test targets', 'slug' => 'governed-targets', 'owner_user_id' => $requester->id, 'cloud_account_id' => $account->id, 'region' => 'uksouth', 'resource_group_name' => 'rg-governed']);
        foreach ([$requester, $operator, $approver, $reviewer] as $user) {
            $group->members()->attach($user, ['role' => 'vm_owner']);
        }
        $blueprint->groupAccesses()->create(['vm_group_id' => $group->id, 'allowed_roles' => ['vm_owner']]);
        $vm = VirtualMachine::create(['vm_group_id' => $group->id, 'cloud_account_id' => $account->id, 'owner_user_id' => $requester->id,
            'name' => 'target-one', 'provider' => $provider, 'status' => 'running', 'external_id' => $provider === 'azure' ? '/subscriptions/test/resourceGroups/rg-governed/providers/Microsoft.Compute/virtualMachines/target-one' : 'mock/target-one',
            'region' => 'uksouth', 'resource_group_name' => 'rg-governed', 'size' => 'Standard_B2s', 'image' => 'ubuntu-24.04', 'os_disk_gb' => 32, 'private_ip' => '192.0.2.20']);

        return [$blueprint->fresh(), $requester, $operator, $reviewer, $approver, $vm];
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->value('id')]);
    }

    private function schema(): array
    {
        return ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];
    }

    private function assertDatabaseMutationRejected(callable $mutation): void
    {
        try {
            $mutation();
            $this->fail('Expected the database governance trigger to reject the mutation.');
        } catch (QueryException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }
}
