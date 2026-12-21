<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Enums\JobStatus;
use App\Jobs\ProvisionVirtualMachine;
use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\CloudWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RbacWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $member;

    private User $viewer;

    private VmGroup $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['_token' => 'test-token']);
        $systemRoles = Role::where('is_system', true)->pluck('id', 'name');
        $this->admin = User::factory()->create(['role_id' => $systemRoles['administrator']]);
        $this->owner = User::factory()->create(['role_id' => $systemRoles['vm_owner']]);
        $this->member = User::factory()->create(['role_id' => $systemRoles['vm_group_member']]);
        $this->viewer = User::factory()->create(['role_id' => $systemRoles['vm_viewer']]);
        $account = CloudAccount::create([
            'name' => 'Simulator',
            'provider' => 'mock',
            'created_by' => $this->admin->id,
        ]);
        $this->group = VmGroup::create([
            'name' => 'Research',
            'slug' => 'research',
            'owner_user_id' => $this->owner->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-research',
        ]);
        $this->group->members()->sync([
            $this->owner->id => ['role' => GroupRole::Owner->value],
            $this->member->id => ['role' => GroupRole::Member->value],
            $this->viewer->id => ['role' => GroupRole::Viewer->value],
        ]);
    }

    public function test_viewer_cannot_request_a_vm(): void
    {
        $this->actingAs($this->viewer)->post(route('virtual-machines.store'), $this->vmPayload())
            ->assertForbidden();
    }

    public function test_vm_request_form_uses_browser_safe_hostname_and_subnet_validation(): void
    {
        $response = $this->actingAs($this->owner)->get(route('virtual-machines.create'));

        $response->assertOk()
            ->assertSee('pattern="[a-z][a-z0-9\-]{2,62}"', false)
            ->assertSee('subnetSelect.required = subnetIsRequired;', false)
            ->assertSee("subnetManual.required = (selectedProvider === 'azure' || selectedProvider === 'aws') && manualMode;", false);
    }

    public function test_orphan_index_resolves_its_services_from_the_container(): void
    {
        $this->actingAs($this->admin)
            ->get(route('orphans.index'))
            ->assertOk()
            ->assertSee('Orphaned resources');
    }

    public function test_draft_blueprint_cannot_open_request_form_and_published_blueprint_filters_groups_by_provider(): void
    {
        $blueprint = Blueprint::create([
            'name' => 'azure-linux-test',
            'label' => 'Azure Linux test',
            'provider' => 'azure',
            'status' => 'draft',
            'schema' => ['type' => 'object', 'properties' => []],
            'defaults' => [],
        ]);

        $this->actingAs($this->owner)
            ->get(route('virtual-machines.create', ['blueprint' => $blueprint->name]))
            ->assertRedirect(route('blueprints.show', $blueprint))
            ->assertSessionHas('warning');

        $azureAccount = CloudAccount::create([
            'name' => 'Azure enabled',
            'provider' => 'azure',
            'enabled' => true,
            'created_by' => $this->admin->id,
        ]);
        $azureGroup = VmGroup::create([
            'name' => 'Azure workloads',
            'slug' => 'azure-workloads',
            'owner_user_id' => $this->owner->id,
            'cloud_account_id' => $azureAccount->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-azure-workloads',
        ]);
        $azureGroup->members()->attach($this->owner->id, ['role' => GroupRole::Owner->value]);
        $blueprint->update(['version' => '1.0.0']);
        $blueprint->publishVersion('Catalogue test release.', $this->admin->id);
        $blueprint->groupAccesses()->create([
            'vm_group_id' => $azureGroup->id,
            'allowed_roles' => [GroupRole::Owner->value],
        ]);

        $this->actingAs($this->owner)
            ->get(route('virtual-machines.create', ['blueprint' => $blueprint->name]))
            ->assertOk()
            ->assertSee('Azure workloads · Azure enabled')
            ->assertDontSee('Research · Simulator');
    }

    public function test_group_member_build_requires_owner_approval(): void
    {
        Queue::fake();
        $response = $this->actingAs($this->member)->post(route('virtual-machines.store'), $this->vmPayload());
        $job = ProvisioningJob::firstOrFail();

        $response->assertRedirect(route('jobs.show', $job));
        $this->assertSame(JobStatus::PendingApproval, $job->status);
        Queue::assertNotPushed(ProvisionVirtualMachine::class);

        $this->actingAs($this->owner)->post(route('jobs.approve', $job), ['_token' => 'test-token'])->assertRedirect();
        $this->assertSame(JobStatus::Queued, $job->fresh()->status);
        Queue::assertPushed(ProvisionVirtualMachine::class);
    }

    public function test_owner_build_is_queued_immediately(): void
    {
        Queue::fake();
        $this->actingAs($this->owner)->post(route('virtual-machines.store'), $this->vmPayload())
            ->assertRedirect();

        $this->assertSame(JobStatus::Queued, ProvisioningJob::firstOrFail()->status);
        Queue::assertPushed(ProvisionVirtualMachine::class);
    }

    public function test_azure_build_is_rejected_before_queueing_without_a_subnet(): void
    {
        Queue::fake();
        $this->group->cloudAccount->update(['provider' => 'azure']);

        $this->actingAs($this->owner)->post(route('virtual-machines.store'), $this->vmPayload())
            ->assertSessionHasErrors('subnet_id');

        $this->assertDatabaseCount('virtual_machines', 0);
        $this->assertDatabaseCount('provisioning_jobs', 0);
        Queue::assertNothingPushed();
    }

    public function test_azure_build_is_rejected_when_the_size_is_unavailable_for_the_subscription(): void
    {
        Queue::fake();
        $this->fakeAzureSizes(['Standard_D2s_v3']);
        $this->group->cloudAccount->update(['provider' => 'azure']);

        $this->actingAs($this->owner)->post(route('virtual-machines.store'), [
            ...$this->vmPayload(),
            'size' => 'Standard_B2s',
            'subnet_id' => '/subscriptions/test/resourceGroups/network/providers/Microsoft.Network/virtualNetworks/core/subnets/default',
        ])->assertSessionHasErrors('size');

        $this->assertDatabaseCount('virtual_machines', 0);
        $this->assertDatabaseCount('provisioning_jobs', 0);
        Queue::assertNothingPushed();
    }

    public function test_azure_build_is_not_persisted_or_queued_when_preflight_fails(): void
    {
        Queue::fake();
        $this->fakeAzureSizes(['Standard_D2s_v3'], false);
        $this->group->cloudAccount->update(['provider' => 'azure']);

        $this->actingAs($this->owner)->post(route('virtual-machines.store'), [
            ...$this->vmPayload(),
            'size' => 'Standard_D2s_v3',
            'subnet_id' => '/subscriptions/test/resourceGroups/network/providers/Microsoft.Network/virtualNetworks/core/subnets/default',
        ])->assertSessionHasErrors('preflight');

        $this->assertDatabaseCount('virtual_machines', 0);
        $this->assertDatabaseCount('provisioning_jobs', 0);
        Queue::assertNothingPushed();
    }

    public function test_build_member_can_run_an_authorised_preflight(): void
    {
        $this->fakeAzureSizes(['Standard_D2s_v3']);
        $this->group->cloudAccount->update(['provider' => 'azure']);

        $payload = [
            'size' => 'Standard_D2s_v3',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'subnet_id' => '/subscriptions/test/resourceGroups/network/providers/Microsoft.Network/virtualNetworks/core/subnets/default',
        ];
        $this->actingAs($this->member)->postJson(route('groups.preflight', $this->group), $payload)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('checks.0.key', 'sku');
        $this->actingAs($this->viewer)->postJson(route('groups.preflight', $this->group), $payload)
            ->assertForbidden();
    }

    public function test_preflight_worker_failure_is_returned_as_json(): void
    {
        $this->group->cloudAccount->update(['provider' => 'aws']);
        Http::fake([
            '*/v1/capabilities/preflight' => Http::response([
                'detail' => [
                    'code' => 'WorkerFailure',
                    'message' => 'The provider request failed.',
                ],
            ], 502),
        ]);

        $this->actingAs($this->member)->postJson(route('groups.preflight', $this->group), [
            'size' => 't4g.micro',
            'image' => 'ami-0123456789abcdef0',
            'subnet_id' => 'subnet-0123456789abcdef0',
        ])->assertStatus(502)
            ->assertHeader('content-type', 'application/json')
            ->assertJsonPath('message', 'AWS preflight could not be completed. Check the cloud connection and try again.');
    }

    public function test_aws_preflight_accepts_the_controlled_blueprint_image_key(): void
    {
        $this->group->cloudAccount->update(['provider' => 'aws']);
        Http::fake([
            '*/v1/capabilities/preflight' => Http::response([
                'ok' => true,
                'checks' => [['key' => 'aws_ami', 'status' => 'pass', 'message' => 'Resolved approved AMI.']],
            ]),
        ]);

        $this->actingAs($this->member)->postJson(route('groups.preflight', $this->group), [
            'size' => 't4g.nano',
            'image' => 'ubuntu-24.04',
            'subnet_id' => 'subnet-0123456789abcdef0',
        ])->assertOk()->assertJsonPath('checks.0.key', 'aws_ami');

        $this->actingAs($this->member)->postJson(route('groups.preflight', $this->group), [
            'size' => 't4g.nano',
            'image' => 'ami-0123456789abcdef0',
            'subnet_id' => 'subnet-0123456789abcdef0',
        ])->assertOk();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/capabilities/preflight')
            && $request['image'] === 'ubuntu-24.04');
    }

    public function test_preflight_validation_errors_are_json_for_json_requests(): void
    {
        $this->group->cloudAccount->update(['provider' => 'aws']);

        $this->actingAs($this->member)->postJson(route('groups.preflight', $this->group), [
            'size' => 't4g.nano',
            'image' => 'not-an-approved-image',
        ])->assertUnprocessable()
            ->assertHeader('content-type', 'application/json')
            ->assertJsonValidationErrors('image');

        $this->actingAs($this->member)->from(route('virtual-machines.create'))
            ->post(route('groups.preflight', $this->group), [
                'size' => 't4g.nano',
                'image' => 'not-an-approved-image',
            ])->assertRedirect(route('virtual-machines.create'))
            ->assertSessionHasErrors('image');
    }

    public function test_group_vm_size_catalog_is_cached_and_filters_to_supported_sizes(): void
    {
        $this->fakeAzureSizes(['Standard_D2s_v3', 'Standard_D4s_v3']);
        $this->group->cloudAccount->update(['provider' => 'azure']);

        $url = route('groups.vm-sizes', $this->group);
        $this->actingAs($this->owner)->getJson($url)
            ->assertOk()
            ->assertJsonPath('location', 'uksouth')
            ->assertJsonCount(1, 'sizes')
            ->assertJsonPath('sizes.0.name', 'Standard_D2s_v3');
        $this->actingAs($this->owner)->getJson($url)->assertOk();

        Http::assertSentCount(1);
    }

    public function test_only_administrator_can_open_cloud_accounts(): void
    {
        $this->actingAs($this->owner)->get(route('cloud-accounts.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('cloud-accounts.index'))->assertOk();
    }

    public function test_administrator_can_edit_an_azure_subscription_without_replacing_its_secret(): void
    {
        $account = CloudAccount::create([
            'name' => 'Azure development',
            'provider' => 'azure',
            'tenant_id' => 'tenant-old',
            'subscription_id' => 'subscription-old',
            'client_id' => 'client-old',
            'credentials' => ['client_secret' => 'keep-this-secret'],
            'enabled' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)->put(route('cloud-accounts.update', $account), [
            '_token' => 'test-token',
            'name' => 'Azure development',
            'provider' => 'azure',
            'tenant_id' => 'tenant-new',
            'subscription_id' => 'subscription-new',
            'client_id' => 'client-new',
            'client_secret' => '',
            'enabled' => '1',
        ])->assertRedirect(route('cloud-accounts.index'));

        $account->refresh();
        $this->assertSame('subscription-new', $account->subscription_id);
        $this->assertSame('keep-this-secret', $account->credentials['client_secret']);
    }

    public function test_administrator_can_configure_a_dedicated_aws_workload_security_group_without_losing_connectivity_settings(): void
    {
        $accountId = '123456789012';
        $account = CloudAccount::create([
            'name' => 'AWS development',
            'provider' => 'aws',
            'settings' => [
                'aws_account_id' => $accountId,
                'aws_default_region' => 'eu-west-2',
                'aws_role_arn' => "arn:aws:iam::{$accountId}:role/intelliconops-worker",
                'aws_trust_anchor_arn' => "arn:aws:rolesanywhere:eu-west-2:{$accountId}:trust-anchor/anchor-id",
                'aws_profile_arn' => "arn:aws:rolesanywhere:eu-west-2:{$accountId}:profile/profile-id",
                'connectivity_config' => ['key_name' => 'intelliconops-key', 'private_subnet_cidr' => '10.1.1.0/24'],
            ],
            'enabled' => false,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)->put(route('cloud-accounts.update', $account), [
            '_token' => 'test-token',
            'name' => $account->name,
            'provider' => 'aws',
            'aws_account_id' => $accountId,
            'aws_default_region' => 'eu-west-2',
            'aws_role_arn' => "arn:aws:iam::{$accountId}:role/intelliconops-worker",
            'aws_trust_anchor_arn' => "arn:aws:rolesanywhere:eu-west-2:{$accountId}:trust-anchor/anchor-id",
            'aws_profile_arn' => "arn:aws:rolesanywhere:eu-west-2:{$accountId}:profile/profile-id",
            'aws_workload_security_group_id' => 'SG-0123456789ABCDEF0',
        ])->assertRedirect(route('cloud-accounts.index'))->assertSessionHasNoErrors();

        $account->refresh();
        $this->assertSame('sg-0123456789abcdef0', $account->settings['aws_workload_security_group_id']);
        $this->assertSame('intelliconops-key', data_get($account->settings, 'connectivity_config.key_name'));
        $this->assertSame('10.1.1.0/24', data_get($account->settings, 'connectivity_config.private_subnet_cidr'));
    }

    public function test_group_owner_can_move_the_group_to_an_enabled_cloud_account(): void
    {
        $azure = CloudAccount::create([
            'name' => 'Azure test',
            'provider' => 'azure',
            'tenant_id' => 'tenant',
            'subscription_id' => 'subscription',
            'client_id' => 'client',
            'credentials' => ['client_secret' => 'secret'],
            'enabled' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->owner)->put(route('groups.update', $this->group), [
            '_token' => 'test-token',
            'name' => $this->group->name,
            'description' => 'Azure-backed test group',
            'owner_user_id' => $this->owner->id,
            'cloud_account_id' => $azure->id,
            'region' => 'ukwest',
            'resource_group_name' => 'rg-intelliconops-test',
            'monthly_budget' => '100',
        ])->assertRedirect(route('groups.show', $this->group));

        $this->group->refresh();
        $this->assertSame($azure->id, $this->group->cloud_account_id);
        $this->assertSame('rg-intelliconops-test', $this->group->resource_group_name);
    }

    public function test_group_owner_can_retry_a_failed_azure_job_with_a_subnet(): void
    {
        Queue::fake();
        $this->fakeAzurePreflight();
        $account = $this->group->cloudAccount;
        $account->update(['provider' => 'azure']);
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $this->owner->id,
            'name' => 'retry-web-01',
            'provider' => 'azure',
            'status' => 'error',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-retry',
            'network' => ['subnet_id' => '/subscriptions/test/subnets/default'],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Failed,
            'error' => 'Previous failure',
            'provider_error_code' => 'OldError',
            'provider_request_id' => 'old-request',
            'provider_correlation_id' => 'old-correlation',
            'provider_error' => ['code' => 'OldError'],
        ]);

        $this->actingAs($this->owner)->post(route('jobs.retry', $job), ['_token' => 'test-token'])
            ->assertRedirect();

        $this->assertSame(JobStatus::Queued, $job->fresh()->status);
        $this->assertNull($job->fresh()->provider_error_code);
        $this->assertNull($job->fresh()->provider_request_id);
        $this->assertNull($job->fresh()->provider_correlation_id);
        $this->assertNull($job->fresh()->provider_error);
        $this->assertSame('requested', $vm->fresh()->status);
        Queue::assertPushed(ProvisionVirtualMachine::class);
    }

    public function test_worker_failure_persists_structured_provider_diagnostics(): void
    {
        $account = $this->group->cloudAccount;
        $account->update(['provider' => 'azure']);
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $this->owner->id,
            'name' => 'diagnostic-web-01',
            'provider' => 'azure',
            'status' => 'requested',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-diagnostics',
            'size' => 'Standard_B2s',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'network' => ['subnet_id' => '/subscriptions/test/resourceGroups/network/providers/Microsoft.Network/virtualNetworks/core/subnets/default'],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Queued,
        ]);
        Http::fake([
            '*/v1/jobs/execute' => Http::response([
                'detail' => [
                    'provider' => 'azure',
                    'code' => 'SkuNotAvailable',
                    'message' => 'The selected VM size is unavailable.',
                    'target' => 'vmSize',
                    'http_status' => 409,
                    'request_id' => 'azure-request-123',
                    'correlation_id' => 'azure-correlation-456',
                    'client_request_id' => 'azure-client-789',
                    'details' => [[
                        'code' => 'CapacityRestriction',
                        'message' => 'No capacity remains.',
                        'target' => 'uksouth',
                    ]],
                    'resources' => [
                        [
                            'provider' => 'azure',
                            'resource_type' => 'resource_group',
                            'name' => 'rg-diagnostics',
                            'resource_id' => '/subscriptions/test/resourceGroups/rg-diagnostics',
                            'phase' => 'placement',
                            'status' => 'reused',
                            'created_by_job' => false,
                            'metadata' => [],
                        ],
                        [
                            'provider' => 'azure',
                            'resource_type' => 'network_interface',
                            'name' => 'diagnostic-web-01-nic',
                            'resource_id' => '/subscriptions/test/resourceGroups/rg-diagnostics/providers/Microsoft.Network/networkInterfaces/diagnostic-web-01-nic',
                            'phase' => 'network',
                            'status' => 'created',
                            'created_by_job' => true,
                            'metadata' => [],
                        ],
                        [
                            'provider' => 'azure',
                            'resource_type' => 'virtual_machine',
                            'name' => 'diagnostic-web-01',
                            'resource_id' => '/subscriptions/test/resourceGroups/rg-diagnostics/providers/Microsoft.Compute/virtualMachines/diagnostic-web-01',
                            'phase' => 'compute',
                            'status' => 'creating',
                            'created_by_job' => true,
                            'metadata' => [],
                        ],
                    ],
                ],
            ], 502),
        ]);

        app(CloudWorker::class)->execute($job);

        $job->refresh();
        $this->assertSame(JobStatus::Failed, $job->status);
        $this->assertSame('SkuNotAvailable', $job->provider_error_code);
        $this->assertSame('azure-request-123', $job->provider_request_id);
        $this->assertSame('azure-correlation-456', $job->provider_correlation_id);
        $this->assertSame(409, $job->provider_error['http_status']);
        $this->assertSame('CapacityRestriction', $job->provider_error['details'][0]['code']);
        $this->assertSame('SkuNotAvailable', $job->events()->where('phase', 'failed')->firstOrFail()->context['code']);
        $this->assertCount(3, $job->resources);
        $this->assertFalse($job->resources->firstWhere('resource_type', 'resource_group')->created_by_job);
        $this->assertTrue($job->resources->firstWhere('resource_type', 'network_interface')->created_by_job);
        $this->assertSame('creating', $job->resources->firstWhere('resource_type', 'virtual_machine')->status);
        $this->actingAs($this->owner)->get(route('jobs.show', $job))
            ->assertOk()
            ->assertSee('SkuNotAvailable')
            ->assertSee('azure-request-123')
            ->assertSee('azure-correlation-456')
            ->assertSee('Provider resource ledger')
            ->assertSee('diagnostic-web-01-nic');
    }

    public function test_successful_worker_response_updates_resource_state_without_losing_ownership(): void
    {
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'ledger-web-01',
            'provider' => 'mock',
            'status' => 'requested',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-ledger',
            'network' => [],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Queued,
        ]);
        $resourceId = '/mock/rg-ledger/ledger-web-01';
        $job->resources()->create([
            'virtual_machine_id' => $vm->id,
            'resource_key' => hash('sha256', strtolower("mock|virtual_machine|{$resourceId}")),
            'provider' => 'mock',
            'resource_type' => 'virtual_machine',
            'name' => 'ledger-web-01',
            'resource_id' => $resourceId,
            'phase' => 'compute',
            'status' => 'creating',
            'created_by_job' => true,
            'metadata' => [],
        ]);
        Http::fake([
            '*/v1/jobs/execute' => Http::response([
                'ok' => true,
                'job_id' => $job->id,
                'result' => [
                    'external_id' => $resourceId,
                    'status' => 'running',
                    'provider' => 'mock',
                ],
                'resources' => [[
                    'provider' => 'mock',
                    'resource_type' => 'virtual_machine',
                    'name' => 'ledger-web-01',
                    'resource_id' => $resourceId,
                    'phase' => 'compute',
                    'status' => 'reused',
                    'created_by_job' => false,
                    'metadata' => ['simulated' => true],
                ]],
            ]),
        ]);

        app(CloudWorker::class)->execute($job);

        $resource = $job->resources()->sole();
        $this->assertSame(JobStatus::Succeeded, $job->fresh()->status);
        $this->assertSame('reused', $resource->status);
        $this->assertTrue($resource->created_by_job);
        $this->assertTrue($resource->metadata['simulated']);
        $this->assertDatabaseCount('provisioning_job_resources', 1);
        $this->assertDatabaseHas('provisioning_job_events', [
            'provisioning_job_id' => $job->id,
            'phase' => 'resources',
        ]);
    }

    public function test_failed_azure_job_is_not_requeued_when_preflight_fails(): void
    {
        Queue::fake();
        $this->fakeAzurePreflight(false);
        $account = $this->group->cloudAccount;
        $account->update(['provider' => 'azure']);
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $this->owner->id,
            'name' => 'blocked-retry-01',
            'provider' => 'azure',
            'status' => 'error',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-retry',
            'size' => 'Standard_D2s_v3',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'network' => ['subnet_id' => '/subscriptions/test/resourceGroups/network/providers/Microsoft.Network/virtualNetworks/core/subnets/default'],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Failed,
            'error' => 'Previous failure',
        ]);

        $this->actingAs($this->owner)->post(route('jobs.retry', $job), ['_token' => 'test-token'])
            ->assertSessionHasErrors('preflight');

        $this->assertSame(JobStatus::Failed, $job->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_group_owner_can_amend_failed_build_parameters_before_retrying(): void
    {
        Queue::fake();
        $this->fakeAzureSizes(['Standard_B2s']);
        $account = $this->group->cloudAccount;
        $account->update(['provider' => 'azure']);
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $this->owner->id,
            'name' => 'amend-web-01',
            'provider' => 'azure',
            'status' => 'error',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-amend',
            'size' => 'Standard_B1s',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'os_disk_gb' => 32,
            'network' => ['subnet_id' => null, 'public_ip' => false],
            'metadata' => ['run_ansible' => false],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Failed,
            'request' => $vm->only(['name', 'region', 'resource_group_name', 'size', 'image', 'os_disk_gb', 'network', 'metadata']),
            'error' => 'Azure builds require a subnet resource ID.',
        ]);
        $subnet = '/subscriptions/test/resourceGroups/network/providers/Microsoft.Network/virtualNetworks/core/subnets/default';

        $this->actingAs($this->owner)->put(route('jobs.parameters.update', $job), [
            '_token' => 'test-token',
            'size' => 'Standard_B2s',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'os_disk_gb' => 64,
            'subnet_id' => $subnet,
            'public_ip' => '1',
            'run_ansible' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $vm->refresh();
        $job->refresh();
        $this->assertSame(JobStatus::Failed, $job->status);
        $this->assertSame('Standard_B2s', $vm->size);
        $this->assertSame(64, $vm->os_disk_gb);
        $this->assertSame($subnet, $vm->network['subnet_id']);
        $this->assertTrue($vm->network['public_ip']);
        $this->assertTrue($vm->metadata['run_ansible']);
        $this->assertSame($subnet, $job->request['network']['subnet_id']);
        Queue::assertNothingPushed();
    }

    public function test_group_member_cannot_amend_failed_build_parameters(): void
    {
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->member->id,
            'name' => 'protected-web-01',
            'provider' => 'azure',
            'status' => 'error',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-protected',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->member->id,
            'action' => 'create',
            'status' => JobStatus::Failed,
        ]);

        $this->actingAs($this->member)->put(route('jobs.parameters.update', $job), [
            '_token' => 'test-token',
            'size' => 'Standard_B2s',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'os_disk_gb' => 32,
            'subnet_id' => '/subscriptions/test/resourceGroups/network/providers/Microsoft.Network/virtualNetworks/core/subnets/default',
        ])->assertForbidden();
    }

    public function test_group_owner_can_compensate_a_failed_create_job_with_owned_resources(): void
    {
        Queue::fake();
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'compensate-web-01',
            'provider' => 'mock',
            'status' => 'error',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-compensate',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Failed,
            'error' => 'VM creation failed.',
        ]);
        $job->resources()->create([
            'virtual_machine_id' => $vm->id,
            'resource_key' => hash('sha256', 'mock|network_interface|nic'),
            'provider' => 'mock',
            'resource_type' => 'network_interface',
            'name' => 'compensate-web-01-nic',
            'resource_id' => '/mock/nic',
            'phase' => 'network',
            'status' => 'created',
            'created_by_job' => true,
            'metadata' => [],
        ]);
        $job->resources()->create([
            'virtual_machine_id' => $vm->id,
            'resource_key' => hash('sha256', 'mock|resource_group|rg'),
            'provider' => 'mock',
            'resource_type' => 'resource_group',
            'name' => 'rg-compensate',
            'resource_id' => '/mock/rg',
            'phase' => 'placement',
            'status' => 'reused',
            'created_by_job' => false,
            'metadata' => [],
        ]);

        $this->actingAs($this->owner)->post(route('jobs.compensate', $job), ['_token' => 'test-token'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $compensateJob = ProvisioningJob::where('action', 'compensate')->sole();
        $this->assertSame(JobStatus::Queued, $compensateJob->status);
        $this->assertSame($vm->id, $compensateJob->virtual_machine_id);
        $this->assertNotNull($compensateJob->request['compensate_resources']);
        $this->assertCount(1, $compensateJob->request['compensate_resources']);
        $this->assertSame('network_interface', $compensateJob->request['compensate_resources'][0]['resource_type']);
        Queue::assertPushed(ProvisionVirtualMachine::class);
    }

    public function test_compensate_rejected_when_job_has_no_owned_resources(): void
    {
        Queue::fake();
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'no-compensate-web-01',
            'provider' => 'mock',
            'status' => 'error',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-nocompensate',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Failed,
            'error' => 'VM creation failed.',
        ]);
        // Only reused resources, nothing owned.
        $job->resources()->create([
            'virtual_machine_id' => $vm->id,
            'resource_key' => hash('sha256', 'mock|resource_group|rg'),
            'provider' => 'mock',
            'resource_type' => 'resource_group',
            'name' => 'rg-nocompensate',
            'resource_id' => '/mock/rg',
            'phase' => 'placement',
            'status' => 'reused',
            'created_by_job' => false,
            'metadata' => [],
        ]);

        $this->actingAs($this->owner)->post(route('jobs.compensate', $job), ['_token' => 'test-token'])
            ->assertRedirect()
            ->assertSessionHas('warning');

        $this->assertDatabaseCount('provisioning_jobs', 1); // Only the original job
        Queue::assertNothingPushed();
    }

    public function test_compensate_rejected_for_non_failed_jobs(): void
    {
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'running-web-01',
            'provider' => 'mock',
            'status' => 'running',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-running',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Succeeded,
        ]);

        $this->actingAs($this->owner)->post(route('jobs.compensate', $job), ['_token' => 'test-token'])
            ->assertStatus(409);
    }

    public function test_compensate_rejected_for_non_create_actions(): void
    {
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'stop-web-01',
            'provider' => 'mock',
            'status' => 'running',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-stop',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'stop',
            'status' => JobStatus::Failed,
        ]);

        $this->actingAs($this->owner)->post(route('jobs.compensate', $job), ['_token' => 'test-token'])
            ->assertStatus(409);
    }

    public function test_group_member_cannot_compensate(): void
    {
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'protected-web-02',
            'provider' => 'mock',
            'status' => 'error',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-protected',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->member->id,
            'action' => 'create',
            'status' => JobStatus::Failed,
        ]);
        $job->resources()->create([
            'virtual_machine_id' => $vm->id,
            'resource_key' => hash('sha256', 'mock|network_interface|nic'),
            'provider' => 'mock',
            'resource_type' => 'network_interface',
            'name' => 'nic',
            'resource_id' => '/mock/nic',
            'phase' => 'network',
            'status' => 'created',
            'created_by_job' => true,
            'metadata' => [],
        ]);

        $this->actingAs($this->member)->post(route('jobs.compensate', $job), ['_token' => 'test-token'])
            ->assertForbidden();
    }

    public function test_compensate_worker_sets_vm_to_compensated(): void
    {
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'compensate-worker-web',
            'provider' => 'mock',
            'status' => 'error',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-comp-worker',
            'size' => 'Standard_B2s',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'compensate',
            'status' => JobStatus::Queued,
            'request' => ['compensate_resources' => [[
                'provider' => 'mock',
                'resource_type' => 'network_interface',
                'name' => 'compensate-worker-web-nic',
                'resource_id' => '/mock/nic',
                'phase' => 'network',
                'status' => 'created',
                'created_by_job' => true,
                'metadata' => [],
            ]]],
        ]);
        Http::fake([
            '*/v1/jobs/execute' => Http::response([
                'ok' => true,
                'job_id' => $job->id,
                'result' => [
                    'status' => 'compensated',
                    'provider' => 'mock',
                    'deleted' => ['network_interface:compensate-worker-web-nic'],
                    'simulated' => true,
                ],
                'resources' => [[
                    'provider' => 'mock',
                    'resource_type' => 'network_interface',
                    'name' => 'compensate-worker-web-nic',
                    'resource_id' => '/mock/nic',
                    'phase' => 'cleanup',
                    'status' => 'deleted',
                    'created_by_job' => true,
                    'metadata' => [],
                ]],
            ]),
        ]);

        app(CloudWorker::class)->execute($job);

        $this->assertSame(JobStatus::Succeeded, $job->fresh()->status);
        $this->assertSame('compensated', $vm->fresh()->status);
        $this->assertDatabaseHas('provisioning_job_resources', [
            'provisioning_job_id' => $job->id,
            'status' => 'deleted',
        ]);
    }

    public function test_owner_can_cancel_a_running_workflow_and_stop_active_automation(): void
    {
        Http::fake([
            '*/v1/automation/jobs/*/cancel' => Http::response(['cancelled' => true]),
        ]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'cancel-workflow-01',
            'provider' => 'mock',
            'external_id' => '/mock/vms/cancel-workflow-01',
            'status' => 'provider_ready',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-cancel',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Running,
        ]);
        $run = $job->workflowRun()->create([
            'virtual_machine_id' => $vm->id,
            'action' => 'create',
            'status' => 'running',
            'started_at' => now(),
        ]);
        $active = $run->addStep('Wait for SSH readiness', 'post_provision', 0, null, [
            'step_key' => 'wait_for_guest', 'step_type' => 'guest_ready',
        ]);
        $active->start();
        $pending = $run->addStep('Configure web server', 'post_provision', 1, null, [
            'step_key' => 'configure_web_server', 'step_type' => 'ansible',
        ]);

        $this->actingAs($this->owner)->post(route('jobs.cancel', $job), [
            '_token' => 'test-token',
            'reason' => 'VM was removed during testing.',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(JobStatus::Cancelled, $job->fresh()->status);
        $this->assertSame('configuration_cancelled', $vm->fresh()->status);
        $this->assertSame('cancelled', $active->fresh()->status);
        $this->assertSame('skipped', $pending->fresh()->status);
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'job.cancelled', 'auditable_id' => $job->id]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), "/v1/automation/jobs/{$job->id}/cancel"));
    }

    public function test_group_viewer_cannot_cancel_a_running_job(): void
    {
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'protected-running-01',
            'provider' => 'mock',
            'status' => 'provisioning',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-protected-running',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Running,
        ]);

        $this->actingAs($this->viewer)->post(route('jobs.cancel', $job), ['_token' => 'test-token'])
            ->assertForbidden();

        $this->assertSame(JobStatus::Running, $job->fresh()->status);
    }

    public function test_reconcile_marks_an_externally_deleted_azure_vm_and_active_workflow_failed(): void
    {
        $account = $this->group->cloudAccount;
        $account->update([
            'provider' => 'azure',
            'tenant_id' => 'tenant-test',
            'subscription_id' => 'subscription-test',
            'client_id' => 'client-test',
            'credentials' => ['client_secret' => 'secret-test'],
        ]);
        Http::fake([
            '*/v1/capabilities/detect-drift' => Http::response([
                'ok' => false,
                'external_id' => '/subscriptions/test/resourceGroups/rg-reconcile/providers/Microsoft.Compute/virtualMachines/reconcile-vm-01',
                'vm_name' => 'reconcile-vm-01',
                'drift_status' => 'unknown',
                'observed_state' => [],
                'drifted_fields' => [],
                'error' => "VM 'reconcile-vm-01' was not found in resource group 'rg-reconcile'. It may have been deleted outside IntelliconOps.",
            ]),
            '*/v1/automation/jobs/*/cancel' => Http::response(['cancelled' => true]),
        ]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $this->owner->id,
            'name' => 'reconcile-vm-01',
            'provider' => 'azure',
            'external_id' => '/subscriptions/test/resourceGroups/rg-reconcile/providers/Microsoft.Compute/virtualMachines/reconcile-vm-01',
            'status' => 'provider_ready',
            'private_ip' => '10.0.0.5',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-reconcile',
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Running,
        ]);
        $run = $job->workflowRun()->create([
            'virtual_machine_id' => $vm->id,
            'action' => 'create',
            'status' => 'running',
            'started_at' => now(),
        ]);
        $step = $run->addStep('Wait for SSH readiness', 'post_provision', 0, null, [
            'step_key' => 'wait_for_guest', 'step_type' => 'guest_ready',
        ]);
        $step->start();
        $job->resources()->create([
            'virtual_machine_id' => $vm->id,
            'resource_key' => hash('sha256', 'azure|virtual_machine|reconcile-vm-01'),
            'provider' => 'azure',
            'resource_type' => 'virtual_machine',
            'name' => 'reconcile-vm-01',
            'resource_id' => $vm->external_id,
            'phase' => 'compute',
            'status' => 'created',
            'created_by_job' => true,
            'metadata' => [],
        ]);

        $this->actingAs($this->owner)->post(route('jobs.reconcile', $job), ['_token' => 'test-token'])
            ->assertRedirect()->assertSessionHas('warning');

        $this->assertSame(JobStatus::Failed, $job->fresh()->status);
        $this->assertSame('ExternalResourceDeleted', $job->fresh()->provider_error_code);
        $this->assertSame('deleted', $vm->fresh()->status);
        $this->assertNull($vm->fresh()->private_ip);
        $this->assertSame('drifted', $vm->fresh()->drift_status);
        $this->assertSame('failed', $step->fresh()->status);
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertDatabaseHas('provisioning_job_resources', ['provisioning_job_id' => $job->id, 'status' => 'deleted']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'vm.external_deletion_reconciled', 'auditable_id' => $vm->id]);
        $this->actingAs($this->owner)->get(route('jobs.show', $job))->assertOk()->assertDontSee('Retry Azure build');
        $this->actingAs($this->owner)->post(route('jobs.retry', $job), ['_token' => 'test-token'])->assertStatus(409);
    }

    private function vmPayload(): array
    {
        return [
            '_token' => 'test-token',
            'vm_group_id' => $this->group->id,
            'name' => 'research-web-01',
            'size' => 'sim-small',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'os_disk_gb' => 32,
        ];
    }

    private function fakeAzureSizes(array $names, bool $preflightPasses = true): void
    {
        Http::fake([
            '*/v1/capabilities/vm-sizes' => Http::response([
                'location' => 'uksouth',
                'zone' => null,
                'sizes' => collect($names)->map(fn (string $name) => [
                    'name' => $name,
                    'family' => 'test-family',
                    'vcpus' => 2,
                    'memory_gb' => 8,
                    'zones' => ['1', '2', '3'],
                ])->all(),
            ]),
            '*/v1/capabilities/preflight' => $this->preflightResponse($preflightPasses),
        ]);
    }

    private function fakeAzurePreflight(bool $passes = true): void
    {
        Http::fake([
            '*/v1/capabilities/preflight' => $this->preflightResponse($passes),
        ]);
    }

    private function preflightResponse(bool $passes)
    {
        return Http::response([
            'ok' => $passes,
            'checks' => [[
                'key' => 'sku',
                'label' => 'VM size placement',
                'status' => $passes ? 'pass' : 'fail',
                'message' => $passes ? 'VM size is available.' : 'VM size is unavailable.',
                'details' => [],
            ]],
        ]);
    }
}
