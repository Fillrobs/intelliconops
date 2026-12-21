<?php

namespace Tests\Feature;

use App\Jobs\ApplyIacPlan;
use App\Models\ApiToken;
use App\Models\CloudAccount;
use App\Models\IacDeployment;
use App\Models\IacLock;
use App\Models\IacResource;
use App\Models\IacRun;
use App\Models\Role;
use App\Models\User;
use App\Models\VmGroup;
use App\Services\IacDeploymentManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IacDeploymentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_token_creates_deployment_and_records_validation_run(): void
    {
        Queue::fake();
        [$user, $token] = $this->iacUserAndToken(['iac.view', 'iac.plan', 'iac.apply']);
        $account = CloudAccount::create([
            'name' => 'IaC Azure',
            'provider' => 'azure',
            'tenant_id' => 'tenant-id',
            'subscription_id' => 'subscription-id',
            'client_id' => 'client-id',
            'credentials' => ['client_secret' => 'top-secret'],
            'settings' => [],
            'enabled' => true,
            'created_by' => $user->id,
        ]);

        $created = $this->withToken($token)->postJson('/api/iac/deployments', [
            'cloud_account_id' => $account->id,
            'name' => 'Phase 3 validation',
            'module_key' => 'core/validation',
            'module_version' => '1.0.0',
        ])->assertCreated()
            ->assertJsonPath('data.cloud_provider', 'azure')
            ->assertJsonPath('data.status', 'draft');

        $deploymentId = $created->json('data.id');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'iac.deployment.created',
            'auditable_type' => 'App\\Models\\IacDeployment',
            'auditable_id' => $deploymentId,
        ]);
        Http::fake([
            '*/v1/iac/validate' => Http::response([
                'ok' => true,
                'opentofu_version' => '1.12.5',
                'steps' => [
                    'init' => ['exit_code' => 0, 'duration_ms' => 10, 'timed_out' => false, 'cancelled' => false, 'output_truncated' => false],
                    'fmt' => ['exit_code' => 0, 'duration_ms' => 5, 'timed_out' => false, 'cancelled' => false, 'output_truncated' => false],
                    'validate' => ['exit_code' => 0, 'duration_ms' => 7, 'timed_out' => false, 'cancelled' => false, 'output_truncated' => false],
                ],
                'diagnostics' => [],
                'error_code' => null,
            ]),
            '*/v1/iac/plan' => Http::response([
                'ok' => true,
                'opentofu_version' => '1.12.5',
                'steps' => [
                    'init' => ['exit_code' => 0, 'duration_ms' => 10],
                    'fmt' => ['exit_code' => 0, 'duration_ms' => 5],
                    'validate' => ['exit_code' => 0, 'duration_ms' => 7],
                    'plan' => ['exit_code' => 0, 'duration_ms' => 8],
                    'show' => ['exit_code' => 0, 'duration_ms' => 4],
                ],
                'diagnostics' => [],
                'plan' => [
                    'summary' => ['add' => 1, 'change' => 0, 'destroy' => 0, 'replace' => 0],
                    'resources' => [[
                        'address' => 'example_resource.demo', 'type' => 'example_resource',
                        'action' => 'create', 'provider' => 'example', 'display_name' => 'demo',
                        'key_changes' => [],
                    ]],
                    'risk' => ['level' => 'low', 'reasons' => []],
                ],
                'plan_hash' => str_repeat('c', 64),
                'saved_plan_reference' => 'iac-artifact://platform/deployment/runs/run/tfplan.enc',
                'plan_json_reference' => 'iac-artifact://platform/deployment/runs/run/plan.json.enc',
                'error_code' => null,
            ]),
            '*/v1/iac/apply' => Http::response([
                'ok' => true,
                'opentofu_version' => '1.12.5',
                'steps' => [
                    'apply' => ['exit_code' => 0, 'duration_ms' => 20],
                    'output' => ['exit_code' => 0, 'duration_ms' => 4],
                    'show' => ['exit_code' => 0, 'duration_ms' => 5],
                ],
                'outputs' => ['resource_id' => 'test-resource-1', 'secret' => 'must-not-persist'],
                'resources' => [[
                    'address' => 'terraform_data.phase5',
                    'resource_type' => 'terraform_data',
                    'provider_name' => 'terraform',
                    'provider_resource_type' => 'terraform_data',
                    'external_id' => 'test-resource-1',
                    'display_name' => 'phase5',
                    'cloud_provider' => 'azure',
                    'region' => null,
                    'sanitized_attributes' => ['id' => 'test-resource-1'],
                    'sensitive_attributes_removed' => true,
                ]],
                'state_reference' => 'iac-artifact://platform/deployment/state/terraform.tfstate.enc',
                'error_code' => null,
            ]),
        ]);

        $this->withToken($token)
            ->postJson("/api/iac/deployments/{$deploymentId}/validate")
            ->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.opentofu_version', '1.12.5');

        $this->assertDatabaseHas('iac_deployments', ['id' => $deploymentId, 'status' => 'ready']);
        $this->assertDatabaseHas('iac_runs', [
            'iac_deployment_id' => $deploymentId,
            'operation' => 'validate',
            'status' => 'succeeded',
        ]);
        Http::assertSent(function ($request) use ($deploymentId) {
            $payload = $request->data();

            return str_ends_with($request->url(), '/v1/iac/validate')
                && $payload['deployment_id'] !== $deploymentId
                && $payload['module_key'] === 'core/validation'
                && ! array_key_exists('files', $payload)
                && ! array_key_exists('command', $payload);
        });

        $this->withToken($token)
            ->getJson("/api/iac/deployments/{$deploymentId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');
        $this->withToken($token)
            ->getJson("/api/iac/deployments/{$deploymentId}/runs")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.operation', 'validate');

        $this->withToken($token)
            ->postJson("/api/iac/deployments/{$deploymentId}/plan")
            ->assertOk()
            ->assertJsonPath('data.operation', 'plan')
            ->assertJsonPath('data.add_count', 1)
            ->assertJsonPath('data.risk_level', 'low')
            ->assertJsonMissingPath('data.saved_plan_reference')
            ->assertJsonMissingPath('data.plan_json_reference');

        $this->assertDatabaseHas('iac_deployments', ['id' => $deploymentId, 'status' => 'awaiting_approval']);
        $this->assertDatabaseHas('iac_runs', [
            'iac_deployment_id' => $deploymentId,
            'operation' => 'plan',
            'status' => 'succeeded',
            'add_count' => 1,
            'risk_level' => 'low',
            'approval_status' => 'awaiting_approval',
        ]);
        $planRun = IacRun::where('iac_deployment_id', $deploymentId)->where('operation', 'plan')->firstOrFail();
        $this->assertTrue($planRun->plan_expires_at->isFuture());
        $this->assertSame(
            $planRun->id,
            IacDeployment::with('latestRun')->findOrFail($deploymentId)->latestRun->id,
        );

        $changedConfigurationPlan = IacRun::create([
            'iac_deployment_id' => $deploymentId,
            'operation' => 'plan',
            'status' => 'succeeded',
            'approval_status' => 'awaiting_approval',
            'started_by' => $user->id,
            'started_at' => now(),
            'finished_at' => now(),
            'configuration_hash' => str_repeat('f', 64),
            'plan_hash' => str_repeat('d', 64),
            'plan_expires_at' => now()->addMinutes(10),
            'saved_plan_reference' => 'iac-artifact://platform/deployment/runs/stale/tfplan.enc',
        ]);
        $this->withToken($token)
            ->postJson("/api/iac/plans/{$changedConfigurationPlan->id}/approve")
            ->assertConflict()
            ->assertJsonPath('message', 'Configuration changed after planning. Generate a new plan.');
        $changedConfigurationPlan->update(['status' => 'failed']);

        $expiredPlan = IacRun::create([
            'iac_deployment_id' => $deploymentId,
            'operation' => 'plan',
            'status' => 'succeeded',
            'approval_status' => 'awaiting_approval',
            'started_by' => $user->id,
            'started_at' => now()->subHour(),
            'finished_at' => now()->subHour(),
            'configuration_hash' => $planRun->configuration_hash,
            'plan_hash' => str_repeat('e', 64),
            'plan_expires_at' => now()->subMinute(),
            'saved_plan_reference' => 'iac-artifact://platform/deployment/runs/expired/tfplan.enc',
        ]);
        $this->withToken($token)
            ->postJson("/api/iac/plans/{$expiredPlan->id}/approve")
            ->assertConflict()
            ->assertJsonPath('message', 'Plan has expired. Generate a new plan.');
        $expiredPlan->update(['status' => 'failed']);

        IacLock::create([
            'iac_deployment_id' => $deploymentId,
            'iac_run_id' => $planRun->id,
            'operation' => 'plan',
            'locked_by' => $user->id,
            'acquired_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);
        $this->withToken($token)
            ->postJson("/api/iac/deployments/{$deploymentId}/plan")
            ->assertConflict()
            ->assertJsonPath('message', 'Deployment currently has another infrastructure operation in progress.')
            ->assertJsonPath('data.error_code', 'IAC_DEPLOYMENT_LOCKED');
        IacLock::whereKey($deploymentId)->delete();

        $this->withToken($token)
            ->postJson("/api/iac/plans/{$planRun->id}/approve")
            ->assertAccepted()
            ->assertJsonPath('data.operation', 'apply')
            ->assertJsonPath('data.status', 'queued');
        Queue::assertPushed(ApplyIacPlan::class);

        $applyRun = IacRun::where('source_plan_run_id', $planRun->id)->firstOrFail();
        app(IacDeploymentManager::class)->applyQueued($applyRun);
        $this->assertDatabaseHas('iac_deployments', ['id' => $deploymentId, 'status' => 'active']);
        $this->assertDatabaseHas('iac_resources', [
            'iac_deployment_id' => $deploymentId,
            'address' => 'terraform_data.phase5',
            'external_id' => 'test-resource-1',
            'sensitive_attributes_removed' => true,
        ]);
        $this->assertDatabaseHas('iac_runs', [
            'id' => $applyRun->id,
            'operation' => 'apply',
            'status' => 'succeeded',
        ]);
        $this->assertSame(
            ['resource_id' => 'test-resource-1'],
            $applyRun->fresh()->result['outputs'],
        );

        $rejectablePlan = IacRun::create([
            'iac_deployment_id' => $deploymentId,
            'operation' => 'plan',
            'status' => 'succeeded',
            'approval_status' => 'awaiting_approval',
            'started_by' => $user->id,
            'started_at' => now(),
            'finished_at' => now(),
            'configuration_hash' => $planRun->configuration_hash,
            'plan_hash' => str_repeat('a', 64),
            'plan_expires_at' => now()->addMinutes(10),
            'saved_plan_reference' => 'iac-artifact://platform/deployment/runs/reject/tfplan.enc',
        ]);
        $this->withToken($token)
            ->postJson("/api/iac/plans/{$rejectablePlan->id}/reject")
            ->assertOk();
        $this->assertDatabaseHas('iac_runs', [
            'id' => $rejectablePlan->id,
            'approval_status' => 'rejected',
            'rejected_by' => $user->id,
        ]);
        $this->assertDatabaseHas('iac_deployments', ['id' => $deploymentId, 'status' => 'active']);
    }

    public function test_token_scope_is_required_in_addition_to_user_permission(): void
    {
        [$user, $token] = $this->iacUserAndToken(['iac.view'], ['iac.view', 'iac.plan']);
        $account = CloudAccount::create([
            'name' => 'Scoped Azure',
            'provider' => 'azure',
            'credentials' => [],
            'settings' => [],
            'enabled' => true,
            'created_by' => $user->id,
        ]);

        $this->withToken($token)->postJson('/api/iac/deployments', [
            'cloud_account_id' => $account->id,
            'name' => 'Should be denied',
            'module_key' => 'core/validation',
            'module_version' => '1.0.0',
        ])->assertForbidden();
    }

    public function test_authorized_token_can_create_controlled_gcp_deployment(): void
    {
        [$user, $token] = $this->iacUserAndToken(['iac.view', 'iac.plan']);
        $account = CloudAccount::create([
            'name' => 'API GCP', 'provider' => 'gcp',
            'credentials' => ['gcp_service_account_key' => '{"safe":"fixture"}'],
            'settings' => [
                'gcp_project_id' => 'example-project', 'gcp_default_region' => 'europe-west2',
                'gcp_service_account_email' => 'worker@example-project.iam.gserviceaccount.com',
                'gcp_disk_encryption_key' => 'projects/example-project/locations/europe-west2/keyRings/intelliconops/cryptoKeys/boot-disk',
            ],
            'enabled' => true, 'created_by' => $user->id,
        ]);
        VmGroup::create([
            'name' => 'API GCP group', 'slug' => 'api-gcp-group', 'owner_user_id' => $user->id,
            'cloud_account_id' => $account->id, 'region' => 'europe-west2', 'resource_group_name' => 'example-project',
        ]);

        $this->withToken($token)->postJson('/api/iac/deployments', [
            'cloud_account_id' => $account->id,
            'name' => 'API GCP deployment',
            'module_key' => 'gcp/linux_vm',
            'module_version' => '1.0.0',
            'inputs' => [
                'project_id' => 'example-project', 'region' => 'europe-west2', 'zone' => 'europe-west2-a',
                'name' => 'api-gcp-01', 'machine_type' => 'e2-micro', 'image' => 'ubuntu-24.04',
                'subnetwork' => 'projects/example-project/regions/europe-west2/subnetworks/workloads',
                'service_account_email' => 'worker@example-project.iam.gserviceaccount.com',
                'ssh_key_reference' => 'platform-automation', 'associate_public_ip' => false,
                'disk_encryption_key' => 'projects/example-project/locations/europe-west2/keyRings/intelliconops/cryptoKeys/boot-disk',
                'root_volume_gb' => 20, 'labels' => ['environment' => 'test'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.cloud_provider', 'gcp')
            ->assertJsonPath('data.module_key', 'gcp/linux_vm')
            ->assertJsonPath('data.inputs.machine_type', 'e2-micro');
    }

    public function test_api_can_run_authorized_non_actionable_drift_check(): void
    {
        [$user, $token] = $this->iacUserAndToken(['iac.view', 'iac.plan']);
        $account = CloudAccount::create([
            'name' => 'IaC drift account',
            'provider' => 'azure',
            'tenant_id' => 'tenant-id',
            'subscription_id' => 'subscription-id',
            'client_id' => 'client-id',
            'credentials' => ['client_secret' => 'secret'],
            'settings' => [],
            'enabled' => true,
            'created_by' => $user->id,
        ]);
        $deployment = IacDeployment::create([
            'cloud_account_id' => $account->id,
            'name' => 'API drift deployment',
            'execution_engine' => 'opentofu',
            'cloud_provider' => 'azure',
            'module_key' => 'azure/linux_vm',
            'module_version' => '1.0.0',
            'state_backend_type' => 'local',
            'status' => 'active',
            'working_directory_key' => fake()->uuid(),
            'inputs' => [],
            'configuration_hash' => str_repeat('a', 64),
            'created_by' => $user->id,
        ]);
        IacResource::create([
            'iac_deployment_id' => $deployment->id,
            'address' => 'azurerm_linux_virtual_machine.linux_vm',
            'resource_type' => 'azurerm_linux_virtual_machine',
            'provider_name' => 'azurerm',
            'cloud_provider' => 'azure',
        ]);
        Http::fake(['*/v1/iac/drift' => Http::response([
            'ok' => true,
            'opentofu_version' => '1.12.5',
            'steps' => ['plan' => ['exit_code' => 0, 'duration_ms' => 8]],
            'diagnostics' => [],
            'plan' => [
                'summary' => ['add' => 0, 'change' => 0, 'destroy' => 0, 'replace' => 0],
                'resources' => [],
                'risk' => ['level' => 'low', 'reasons' => []],
            ],
            'plan_json_reference' => 'iac-artifact://platform/deployment/runs/drift/plan.json.enc',
            'error_code' => null,
        ])]);

        $this->withToken($token)
            ->postJson("/api/iac/deployments/{$deployment->id}/drift")
            ->assertOk()
            ->assertJsonPath('drift_status', 'in_sync')
            ->assertJsonPath('data.operation', 'drift')
            ->assertJsonMissingPath('data.saved_plan_reference')
            ->assertJsonMissingPath('data.plan_json_reference');
        $this->assertDatabaseHas('audit_logs', ['action' => 'iac.drift.completed']);

        [, $viewerToken] = $this->iacUserAndToken(['iac.view']);
        $this->withToken($viewerToken)
            ->postJson("/api/iac/deployments/{$deployment->id}/drift")
            ->assertForbidden();
    }

    public function test_api_destroy_requires_destroy_scope_typed_name_and_dedicated_plan(): void
    {
        Queue::fake();
        [$user, $token] = $this->iacUserAndToken(['iac.view', 'iac.plan', 'iac.apply', 'iac.destroy']);
        $account = CloudAccount::create([
            'name' => 'API destroy account', 'provider' => 'azure',
            'tenant_id' => 'tenant-id', 'subscription_id' => 'subscription-id', 'client_id' => 'client-id',
            'credentials' => ['client_secret' => 'secret'], 'settings' => [],
            'enabled' => true, 'created_by' => $user->id,
        ]);
        $deployment = IacDeployment::create([
            'cloud_account_id' => $account->id, 'name' => 'API governed destroy',
            'execution_engine' => 'opentofu', 'cloud_provider' => 'azure',
            'module_key' => 'azure/linux_vm', 'module_version' => '1.0.0',
            'state_backend_type' => 'local', 'status' => 'active',
            'working_directory_key' => fake()->uuid(), 'inputs' => [],
            'configuration_hash' => str_repeat('7', 64), 'created_by' => $user->id,
        ]);
        IacResource::create([
            'iac_deployment_id' => $deployment->id,
            'address' => 'azurerm_linux_virtual_machine.linux_vm',
            'resource_type' => 'azurerm_linux_virtual_machine',
            'provider_name' => 'azurerm', 'cloud_provider' => 'azure',
        ]);
        Http::fake(['*/v1/iac/destroy-plan' => Http::response([
            'ok' => true, 'opentofu_version' => '1.12.5',
            'steps' => ['plan' => ['exit_code' => 0, 'duration_ms' => 8]], 'diagnostics' => [],
            'plan' => [
                'summary' => ['add' => 0, 'change' => 0, 'destroy' => 1, 'replace' => 0],
                'resources' => [[
                    'address' => 'azurerm_linux_virtual_machine.linux_vm',
                    'type' => 'azurerm_linux_virtual_machine', 'action' => 'delete',
                    'provider' => 'azurerm', 'display_name' => 'linux_vm', 'key_changes' => [],
                ]],
                'risk' => ['level' => 'critical', 'reasons' => []],
            ],
            'plan_hash' => str_repeat('8', 64),
            'saved_plan_reference' => 'iac-artifact://platform/deployment/runs/destroy/tfplan.enc',
            'plan_json_reference' => 'iac-artifact://platform/deployment/runs/destroy/plan.json.enc',
            'error_code' => null,
        ])]);

        $response = $this->withToken($token)
            ->postJson("/api/iac/deployments/{$deployment->id}/destroy-plan")
            ->assertOk()
            ->assertJsonPath('data.operation', 'destroy_plan')
            ->assertJsonPath('data.destroy_count', 1)
            ->assertJsonMissingPath('data.saved_plan_reference');
        $planId = $response->json('data.id');

        $this->withToken($token)->postJson("/api/iac/destroy-plans/{$planId}/approve", [
            'confirmed_name' => 'wrong',
        ])->assertUnprocessable();
        $this->withToken($token)->postJson("/api/iac/destroy-plans/{$planId}/approve", [
            'confirmed_name' => $deployment->name,
        ])->assertAccepted()->assertJsonPath('data.operation', 'destroy');
        Queue::assertPushed(ApplyIacPlan::class);

        [, $limitedToken] = $this->iacUserAndToken(['iac.view', 'iac.plan', 'iac.apply']);
        $this->withToken($limitedToken)
            ->postJson("/api/iac/deployments/{$deployment->id}/destroy-plan")
            ->assertForbidden();
    }

    /** @return array{User, string} */
    private function iacUserAndToken(array $tokenPermissions, ?array $userPermissions = null): array
    {
        $role = Role::create([
            'name' => 'iac-'.uniqid(),
            'label' => 'IaC operator',
            'permissions' => $userPermissions ?? $tokenPermissions,
            'is_system' => false,
        ]);
        $user = User::factory()->create(['role_id' => $role->id, 'active' => true]);
        $raw = 'test-iac-token-'.uniqid();
        ApiToken::create([
            'user_id' => $user->id,
            'name' => 'IaC test token',
            'token' => ApiToken::hashToken($raw),
            'permissions' => $tokenPermissions,
        ]);

        return [$user, $raw];
    }
}
