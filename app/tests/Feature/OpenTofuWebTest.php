<?php

namespace Tests\Feature;

use App\Jobs\ApplyIacPlan;
use App\Models\CloudAccount;
use App\Models\IacDeployment;
use App\Models\IacResource;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\IacDeploymentManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OpenTofuWebTest extends TestCase
{
    use RefreshDatabase;

    public function test_deployment_list_distinguishes_aws_azure_and_gcp_cloud_accounts(): void
    {
        $user = $this->userWithPermissions(['iac.view']);
        Http::fake(['*/v1/diagnostics/iac' => Http::response(['available' => true, 'version' => '1.12.5'])]);

        foreach ([
            ['provider' => 'aws', 'account' => 'AWS Production', 'deployment' => 'AWS workload'],
            ['provider' => 'azure', 'account' => 'Azure Production', 'deployment' => 'Azure workload'],
            ['provider' => 'gcp', 'account' => 'GCP Production', 'deployment' => 'GCP workload'],
        ] as $fixture) {
            $account = CloudAccount::create([
                'name' => $fixture['account'],
                'provider' => $fixture['provider'],
                'enabled' => true,
                'settings' => [],
                'created_by' => $user->id,
            ]);
            IacDeployment::create([
                'cloud_account_id' => $account->id,
                'name' => $fixture['deployment'],
                'execution_engine' => 'opentofu',
                'cloud_provider' => $fixture['provider'],
                'module_key' => $fixture['provider'].'/linux_vm',
                'module_version' => '1.0.0',
                'state_backend_type' => 'local',
                'status' => 'active',
                'working_directory_key' => fake()->uuid(),
                'inputs' => [],
                'configuration_hash' => hash('sha256', $fixture['provider']),
                'created_by' => $user->id,
            ]);
        }

        $this->actingAs($user)->get(route('opentofu.index'))
            ->assertOk()
            ->assertSee('intelliconops.css?v=20261208-ai-provenance', false)
            ->assertSee('cloud-provider-aws', false)
            ->assertSee('cloud-provider-azure', false)
            ->assertSee('cloud-provider-gcp', false)
            ->assertSee('Amazon Web Services cloud account')
            ->assertSee('Microsoft Azure cloud account')
            ->assertSee('Google Cloud Platform cloud account')
            ->assertSee('AWS Production')
            ->assertSee('Azure Production')
            ->assertSee('GCP Production');
    }

    public function test_operator_can_create_view_and_validate_a_deployment_in_the_frontend(): void
    {
        Queue::fake();
        $user = $this->userWithPermissions(['iac.view', 'iac.plan', 'iac.apply']);
        $account = $this->cloudAccount($user);
        Http::fake([
            '*/v1/diagnostics/iac' => Http::response([
                'available' => true,
                'version' => '1.12.5',
                'executable' => 'tofu',
                'workspace_root' => '/var/lib/intelliconops/iac',
                'plugin_cache' => '/var/cache/intelliconops/tofu/plugins',
            ]),
            '*/v1/iac/validate' => Http::response($this->successfulValidation()),
            '*/v1/iac/plan' => Http::response($this->successfulPlan()),
        ]);

        $this->actingAs($user)->get(route('opentofu.index'))
            ->assertOk()
            ->assertSee('OpenTofu 1.12.5')
            ->assertSee('New deployment')
            ->assertSee('Azure · Ubuntu 24.04 Linux VM')
            ->assertSee('Subnets are loaded securely')
            ->assertSee($account->name);

        $response = $this->actingAs($user)->post(route('opentofu.store'), [
            'cloud_account_id' => $account->id,
            'name' => 'Frontend validation',
            'description' => 'Visible Phase 3 deployment',
            'module_key' => 'core/validation',
            'module_version' => '1.0.0',
        ]);
        $deployment = IacDeployment::firstOrFail();
        $response->assertRedirect(route('opentofu.show', $deployment));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'iac.deployment.created',
            'auditable_type' => 'App\\Models\\IacDeployment',
            'auditable_id' => $deployment->id,
        ]);

        $this->actingAs($user)->get(route('opentofu.show', $deployment))
            ->assertOk()
            ->assertSee('Frontend validation')
            ->assertSee('No validation runs yet.')
            ->assertSee('id="iacHelpModal"', false)
            ->assertSee('Page help')
            ->assertDontSee('Explain this plan')
            ->assertDontSee('Explain runs')
            ->assertSee('Understanding this OpenTofu page')
            ->assertSee('Generating a plan does not create, change or remove cloud resources.')
            ->assertSee('Uses the approved saved plan to make cloud changes')
            ->assertSee('data-iac-processing="validate"', false)
            ->assertSee('data-iac-processing="plan"', false)
            ->assertSee('id="iacProcessingModal"', false)
            ->assertSee('This can take several minutes. Please keep this page open.');

        $this->actingAs($user)->post(route('opentofu.validate', $deployment))
            ->assertRedirect(route('opentofu.show', $deployment))
            ->assertSessionHas('success');

        $this->actingAs($user)->get(route('opentofu.show', $deployment->fresh()))
            ->assertOk()
            ->assertSee('Succeeded')
            ->assertSee('OpenTofu 1.12.5')
            ->assertSee('Initialise');

        $this->actingAs($user)->post(route('opentofu.plan', $deployment))
            ->assertRedirect(route('opentofu.show', $deployment))
            ->assertSessionHas('success');

        $this->actingAs($user)->get(route('opentofu.show', $deployment->fresh()))
            ->assertOk()
            ->assertSee('Latest saved plan')
            ->assertSee('No infrastructure changes in this plan.')
            ->assertSee('Approve &amp; apply', false)
            ->assertDontSee('iac-artifact://');

        $plan = $deployment->runs()->where('operation', 'plan')->firstOrFail();
        $this->actingAs($user)->post(route('opentofu.plans.approve', [$deployment, $plan]))
            ->assertRedirect(route('opentofu.show', $deployment))
            ->assertSessionHas('success');
        Queue::assertPushed(ApplyIacPlan::class);

        $this->actingAs($user)->get(route('opentofu.show', $deployment->fresh()))
            ->assertOk()
            ->assertSee('Applying')
            ->assertSee('Queued')
            ->assertSee('Latest run')
            ->assertSee('Earlier run')
            ->assertSee('Run #');
    }

    public function test_viewer_can_browse_but_cannot_create_or_validate(): void
    {
        $viewer = $this->userWithPermissions(['iac.view']);
        $owner = $this->userWithPermissions(['iac.view', 'iac.plan']);
        $account = $this->cloudAccount($owner);
        $deployment = IacDeployment::create([
            'cloud_account_id' => $account->id,
            'name' => 'Read only deployment',
            'execution_engine' => 'opentofu',
            'cloud_provider' => 'azure',
            'module_key' => 'core/validation',
            'module_version' => '1.0.0',
            'state_backend_type' => 'local',
            'status' => 'draft',
            'working_directory_key' => fake()->uuid(),
            'inputs' => [],
            'configuration_hash' => str_repeat('a', 64),
            'created_by' => $owner->id,
        ]);
        Http::fake(['*/v1/diagnostics/iac' => Http::response([], 503)]);

        $this->actingAs($viewer)->get(route('opentofu.index'))
            ->assertOk()
            ->assertSee('Read only deployment')
            // The help modal explains the form by name, so assert the actual
            // create form inputs are absent rather than the heading text.
            ->assertDontSee('id="iac_name"')
            ->assertDontSee('name="cloud_account_id"');
        $this->actingAs($viewer)->post(route('opentofu.store'), [])->assertForbidden();
        $this->actingAs($viewer)->post(route('opentofu.validate', $deployment))->assertForbidden();
    }

    public function test_planner_can_load_azure_subnets_for_the_selected_connection(): void
    {
        $user = $this->userWithPermissions(['iac.view', 'iac.plan']);
        $account = $this->cloudAccount($user);
        Http::fake(['*/v1/capabilities/subnets' => Http::response([
            'ok' => true,
            'subnets' => [
                [
                    'id' => '/subscriptions/subscription-id/resourceGroups/rg-network/providers/Microsoft.Network/virtualNetworks/vnet-prod/subnets/workloads',
                    'name' => 'workloads', 'vnet_name' => 'vnet-prod',
                    'resource_group' => 'rg-network', 'address_prefix' => '10.20.1.0/24',
                ],
                [
                    'id' => '/subscriptions/subscription-id/resourceGroups/rg-network/providers/Microsoft.Network/virtualNetworks/vnet-prod/subnets/GatewaySubnet',
                    'name' => 'GatewaySubnet', 'vnet_name' => 'vnet-prod',
                    'resource_group' => 'rg-network', 'address_prefix' => '10.20.255.0/27',
                ],
                [
                    'id' => '/subscriptions/another-subscription/resourceGroups/rg-network/providers/Microsoft.Network/virtualNetworks/vnet-other/subnets/foreign',
                    'name' => 'foreign', 'vnet_name' => 'vnet-other',
                    'resource_group' => 'rg-network', 'address_prefix' => '10.30.1.0/24',
                ],
            ],
        ])]);

        $this->actingAs($user)
            ->getJson(route('opentofu.cloud-accounts.subnets', $account).'?region=uksouth')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'workloads')
            ->assertJsonPath('data.0.label', 'workloads — rg-network · vnet-prod · 10.20.1.0/24');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/capabilities/subnets')
            && $request['provider'] === 'azure'
            && $request['region'] === 'uksouth');
    }

    public function test_planner_can_load_gcp_subnetworks_and_approved_machine_types(): void
    {
        $user = $this->userWithPermissions(['iac.view', 'iac.plan']);
        $account = CloudAccount::create([
            'name' => 'Phase 8 GCP', 'provider' => 'gcp',
            'credentials' => ['gcp_service_account_key' => '{"safe":"fixture"}'],
            'settings' => [
                'gcp_project_id' => 'example-project', 'gcp_default_region' => 'europe-west2',
                'gcp_service_account_email' => 'worker@example-project.iam.gserviceaccount.com',
                'gcp_disk_encryption_key' => 'projects/example-project/locations/europe-west2/keyRings/intelliconops/cryptoKeys/boot-disk',
            ],
            'enabled' => true, 'created_by' => $user->id,
        ]);
        Http::fake([
            '*/v1/diagnostics/iac' => Http::response(['available' => true, 'version' => '1.12.5']),
            '*/v1/capabilities/subnets' => Http::response([
                'ok' => true, 'subnets' => [[
                    'id' => 'https://www.googleapis.com/compute/v1/projects/example-project/regions/europe-west2/subnetworks/workloads',
                    'name' => 'workloads', 'vnet_name' => 'production-vpc',
                    'resource_group' => 'example-project', 'address_prefix' => '10.40.1.0/24',
                ], [
                    'id' => 'https://www.googleapis.com/compute/v1/projects/another-project/regions/europe-west2/subnetworks/foreign',
                    'name' => 'foreign', 'vnet_name' => 'other-vpc',
                    'resource_group' => 'another-project', 'address_prefix' => '10.50.1.0/24',
                ]],
            ]),
            '*/v1/capabilities/vm-sizes' => Http::response([
                'location' => 'europe-west2', 'zone' => 'europe-west2-a',
                'sizes' => [
                    ['name' => 'e2-micro', 'family' => 'e2', 'vcpus' => 2, 'memory_gb' => 1, 'zones' => ['europe-west2-a']],
                    ['name' => 'm3-ultramem-128', 'family' => 'm3', 'vcpus' => 128, 'memory_gb' => 3904, 'zones' => ['europe-west2-a']],
                ],
            ]),
        ]);

        $this->actingAs($user)->get(route('opentofu.index'))
            ->assertOk()
            ->assertSee('GCP · Ubuntu 24.04 Compute Engine VM')
            ->assertSee('gcp-vm-inputs', false)
            ->assertSee('Only approved machine types available in the selected zone are shown.');

        $this->actingAs($user)->getJson(route('opentofu.cloud-accounts.subnets', $account).'?region=europe-west2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'workloads');
        $this->actingAs($user)->getJson(route('opentofu.cloud-accounts.machine-types', $account).'?region=europe-west2&zone=europe-west2-a')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'e2-micro');
    }

    public function test_gcp_linux_vm_inputs_are_controlled_and_apply_links_inventory(): void
    {
        $user = $this->userWithPermissions(['iac.view', 'iac.plan', 'iac.apply']);
        $account = CloudAccount::create([
            'name' => 'Phase 8 GCP', 'provider' => 'gcp',
            'credentials' => ['gcp_service_account_key' => '{"safe":"fixture"}'],
            'settings' => [
                'gcp_project_id' => 'example-project', 'gcp_default_region' => 'europe-west2',
                'gcp_service_account_email' => 'worker@example-project.iam.gserviceaccount.com',
                'gcp_disk_encryption_key' => 'projects/example-project/locations/europe-west2/keyRings/intelliconops/cryptoKeys/boot-disk',
            ],
            'enabled' => true, 'created_by' => $user->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Phase 8 GCP group', 'slug' => 'phase-8-gcp-group', 'owner_user_id' => $user->id,
            'cloud_account_id' => $account->id, 'region' => 'europe-west2', 'resource_group_name' => 'example-project',
        ]);
        $subnetwork = 'https://www.googleapis.com/compute/v1/projects/example-project/regions/europe-west2/subnetworks/workloads';
        $inputs = [
            'project_id' => 'example-project', 'region' => 'europe-west2', 'zone' => 'europe-west2-a',
            'name' => 'prod-app-01', 'machine_type' => 'e2-micro', 'image' => 'ubuntu-24.04',
            'subnetwork' => $subnetwork, 'service_account_email' => 'worker@example-project.iam.gserviceaccount.com',
            'ssh_key_reference' => 'platform-automation', 'associate_public_ip' => '0', 'root_volume_gb' => 20,
            'disk_encryption_key' => 'projects/example-project/locations/europe-west2/keyRings/intelliconops/cryptoKeys/boot-disk',
            'labels' => ['environment' => 'production'],
        ];
        Http::fake(['*/v1/capabilities/preflight' => Http::response([
            'ok' => true, 'checks' => [
                ['key' => 'machine_type', 'label' => 'Machine type', 'status' => 'pass', 'message' => 'Available.', 'details' => []],
            ],
        ])]);

        $response = $this->actingAs($user)->post(route('opentofu.store'), [
            'cloud_account_id' => $account->id, 'name' => 'GCP production VM',
            'module_key' => 'gcp/linux_vm', 'module_version' => '1.0.0', 'inputs' => $inputs,
        ]);
        $deployment = IacDeployment::firstOrFail();
        $response->assertRedirect(route('opentofu.show', $deployment));
        $this->assertFalse($deployment->inputs['associate_public_ip']);

        $plan = $deployment->runs()->create([
            'operation' => 'plan', 'status' => 'succeeded', 'approval_status' => 'approved',
            'started_by' => $user->id, 'approved_by' => $user->id, 'approved_at' => now(),
            'configuration_hash' => $deployment->configuration_hash, 'plan_hash' => str_repeat('9', 64),
            'saved_plan_reference' => 'iac-artifact://platform/'.$deployment->working_directory_key.'/runs/plan/tfplan.enc',
            'plan_expires_at' => now()->addHour(),
        ]);
        $apply = $deployment->runs()->create([
            'source_plan_run_id' => $plan->id, 'operation' => 'apply', 'status' => 'queued',
            'started_by' => $user->id, 'configuration_hash' => $deployment->configuration_hash,
            'plan_hash' => $plan->plan_hash,
        ]);
        $externalId = 'projects/example-project/zones/europe-west2-a/instances/prod-app-01';
        Http::fake(['*/v1/iac/apply' => Http::response([
            'ok' => true, 'opentofu_version' => '1.12.5',
            'steps' => ['apply' => ['exit_code' => 0], 'output' => ['exit_code' => 0], 'show' => ['exit_code' => 0]],
            'outputs' => [
                'resource_id' => $externalId, 'resource_name' => 'prod-app-01',
                'private_ip' => '10.40.1.20', 'network_id' => $subnetwork,
            ],
            'resources' => [[
                'address' => 'google_compute_instance.linux_vm', 'resource_type' => 'google_compute_instance',
                'provider_name' => 'google', 'provider_resource_type' => 'google_compute_instance',
                'external_id' => $externalId, 'display_name' => 'prod-app-01',
                'cloud_provider' => 'gcp', 'region' => 'europe-west2',
                'sanitized_attributes' => ['id' => $externalId, 'name' => 'prod-app-01', 'machine_type' => 'e2-micro', 'zone' => 'europe-west2-a'],
                'sensitive_attributes_removed' => true,
            ]],
            'state_reference' => 'iac-artifact://platform/'.$deployment->working_directory_key.'/state/terraform.tfstate.enc',
        ])]);

        $outcome = app(IacDeploymentManager::class)->applyQueued($apply);

        $this->assertTrue($outcome['ok']);
        $vm = VirtualMachine::where('external_id', $externalId)->firstOrFail();
        $this->assertSame($deployment->id, $vm->iac_deployment_id);
        $this->assertSame($group->id, $vm->vm_group_id);
        $this->assertSame('10.40.1.20', $vm->private_ip);
        $this->assertSame('gcp/linux_vm', $vm->metadata['iac_module']);
    }

    public function test_aws_linux_vm_inputs_are_controlled_and_apply_links_inventory(): void
    {
        $user = $this->userWithPermissions(['iac.view', 'iac.plan', 'iac.apply']);
        $account = CloudAccount::create([
            'name' => 'Phase 6 AWS', 'provider' => 'aws', 'settings' => ['aws_default_region' => 'eu-west-2'],
            'credentials' => [], 'enabled' => true, 'created_by' => $user->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Phase 6 AWS group', 'slug' => 'phase-6-aws-group', 'owner_user_id' => $user->id,
            'cloud_account_id' => $account->id, 'region' => 'eu-west-2', 'resource_group_name' => 'vpc-phase6',
        ]);
        $inputs = [
            'region' => 'eu-west-2', 'name' => 'prod-app-01', 'instance_type' => 't4g.micro',
            'image' => 'ubuntu-24.04', 'subnet_id' => 'subnet-0123456789abcdef0',
            'security_group_id' => 'sg-0123456789abcdef0', 'key_name' => 'intelliconops-key',
            'associate_public_ip' => '0', 'root_volume_gb' => 32,
        ];

        $response = $this->actingAs($user)->post(route('opentofu.store'), [
            'cloud_account_id' => $account->id, 'name' => 'AWS production VM',
            'module_key' => 'aws/linux_vm', 'module_version' => '1.0.0', 'inputs' => $inputs,
        ]);
        $deployment = IacDeployment::firstOrFail();
        $response->assertRedirect(route('opentofu.show', $deployment));
        $this->assertFalse($deployment->inputs['associate_public_ip']);

        $plan = $deployment->runs()->create([
            'operation' => 'plan', 'status' => 'succeeded', 'approval_status' => 'approved',
            'started_by' => $user->id, 'approved_by' => $user->id, 'approved_at' => now(),
            'configuration_hash' => $deployment->configuration_hash, 'plan_hash' => str_repeat('a', 64),
            'saved_plan_reference' => 'iac-artifact://platform/'.$deployment->working_directory_key.'/runs/plan/tfplan.enc',
            'plan_expires_at' => now()->addHour(),
        ]);
        $apply = $deployment->runs()->create([
            'source_plan_run_id' => $plan->id, 'operation' => 'apply', 'status' => 'queued',
            'started_by' => $user->id, 'configuration_hash' => $deployment->configuration_hash,
            'plan_hash' => $plan->plan_hash,
        ]);
        Http::fake(['*/v1/iac/apply' => Http::response([
            'ok' => true, 'opentofu_version' => '1.12.5',
            'steps' => ['apply' => ['exit_code' => 0], 'output' => ['exit_code' => 0], 'show' => ['exit_code' => 0]],
            'outputs' => [
                'resource_id' => 'i-0123456789abcdef0', 'resource_name' => 'prod-app-01',
                'private_ip' => '10.0.1.20', 'network_id' => $inputs['subnet_id'],
            ],
            'resources' => [[
                'address' => 'aws_instance.linux_vm', 'resource_type' => 'aws_instance',
                'provider_name' => 'aws', 'provider_resource_type' => 'aws_instance',
                'external_id' => 'i-0123456789abcdef0', 'display_name' => 'linux_vm',
                'cloud_provider' => 'aws', 'region' => 'eu-west-2',
                'sanitized_attributes' => ['id' => 'i-0123456789abcdef0', 'instance_type' => 't4g.micro'],
                'sensitive_attributes_removed' => true,
            ]],
            'state_reference' => 'iac-artifact://platform/'.$deployment->working_directory_key.'/state/terraform.tfstate.enc',
        ])]);

        $outcome = app(IacDeploymentManager::class)->applyQueued($apply);

        $this->assertTrue($outcome['ok']);
        $vm = VirtualMachine::where('external_id', 'i-0123456789abcdef0')->firstOrFail();
        $this->assertSame($deployment->id, $vm->iac_deployment_id);
        $this->assertSame($group->id, $vm->vm_group_id);
        $this->assertSame('10.0.1.20', $vm->private_ip);
    }

    public function test_azure_linux_vm_inputs_are_controlled_and_apply_links_inventory(): void
    {
        $user = $this->userWithPermissions(['iac.view', 'iac.plan', 'iac.apply']);
        $account = CloudAccount::create([
            'name' => 'Phase 7 Azure', 'provider' => 'azure', 'tenant_id' => 'tenant-id',
            'subscription_id' => 'subscription-id', 'client_id' => 'client-id',
            'credentials' => ['client_secret' => 'secret'], 'settings' => [],
            'enabled' => true, 'created_by' => $user->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Phase 7 Azure group', 'slug' => 'phase-7-azure-group', 'owner_user_id' => $user->id,
            'cloud_account_id' => $account->id, 'region' => 'uksouth', 'resource_group_name' => 'rg-production',
        ]);
        $group->members()->attach($user, ['role' => 'vm_owner']);
        $subnetId = '/subscriptions/subscription-id/resourceGroups/rg-network/providers/Microsoft.Network/virtualNetworks/vnet-prod/subnets/workloads';
        $inputs = [
            'region' => 'uksouth', 'resource_group_name' => 'rg-production', 'name' => 'prod-app-01',
            'size' => 'Standard_B2ats_v2', 'image' => 'ubuntu-24.04', 'subnet_id' => $subnetId,
            'ssh_key_reference' => 'platform-automation', 'associate_public_ip' => '0', 'root_volume_gb' => 32,
        ];

        $response = $this->actingAs($user)->post(route('opentofu.store'), [
            'cloud_account_id' => $account->id, 'name' => 'Azure production VM',
            'module_key' => 'azure/linux_vm', 'module_version' => '1.0.0', 'inputs' => $inputs,
        ]);
        $deployment = IacDeployment::firstOrFail();
        $response->assertRedirect(route('opentofu.show', $deployment));
        $this->assertFalse($deployment->inputs['associate_public_ip']);

        $plan = $deployment->runs()->create([
            'operation' => 'plan', 'status' => 'succeeded', 'approval_status' => 'approved',
            'started_by' => $user->id, 'approved_by' => $user->id, 'approved_at' => now(),
            'configuration_hash' => $deployment->configuration_hash, 'plan_hash' => str_repeat('d', 64),
            'saved_plan_reference' => 'iac-artifact://platform/'.$deployment->working_directory_key.'/runs/plan/tfplan.enc',
            'plan_expires_at' => now()->addHour(),
        ]);
        $apply = $deployment->runs()->create([
            'source_plan_run_id' => $plan->id, 'operation' => 'apply', 'status' => 'queued',
            'started_by' => $user->id, 'configuration_hash' => $deployment->configuration_hash,
            'plan_hash' => $plan->plan_hash,
        ]);
        $externalId = '/subscriptions/subscription-id/resourceGroups/rg-production/providers/Microsoft.Compute/virtualMachines/prod-app-01';
        Http::fake(['*/v1/iac/apply' => Http::response([
            'ok' => true, 'opentofu_version' => '1.12.5',
            'steps' => ['apply' => ['exit_code' => 0], 'output' => ['exit_code' => 0], 'show' => ['exit_code' => 0]],
            'outputs' => [
                'resource_id' => $externalId, 'resource_name' => 'prod-app-01',
                'private_ip' => '10.20.1.20', 'network_id' => $subnetId,
            ],
            'resources' => [[
                'address' => 'azurerm_linux_virtual_machine.linux_vm',
                'resource_type' => 'azurerm_linux_virtual_machine', 'provider_name' => 'azurerm',
                'provider_resource_type' => 'azurerm_linux_virtual_machine', 'external_id' => $externalId,
                'display_name' => 'prod-app-01', 'cloud_provider' => 'azure', 'region' => 'uksouth',
                'sanitized_attributes' => ['id' => $externalId, 'name' => 'prod-app-01', 'size' => 'Standard_B2ats_v2'],
                'sensitive_attributes_removed' => true,
            ], [
                'address' => 'azurerm_network_interface.linux_vm',
                'resource_type' => 'azurerm_network_interface', 'provider_name' => 'azurerm',
                'provider_resource_type' => 'azurerm_network_interface',
                'external_id' => '/subscriptions/subscription-id/resourceGroups/rg-production/providers/Microsoft.Network/networkInterfaces/prod-app-01-nic',
                'display_name' => 'prod-app-01-nic', 'cloud_provider' => 'azure', 'region' => 'uksouth',
                'sanitized_attributes' => ['name' => 'prod-app-01-nic', 'private_ip' => '10.20.1.20'],
                'sensitive_attributes_removed' => false,
            ]],
            'state_reference' => 'iac-artifact://platform/'.$deployment->working_directory_key.'/state/terraform.tfstate.enc',
        ])]);

        $outcome = app(IacDeploymentManager::class)->applyQueued($apply);

        $this->assertTrue($outcome['ok']);
        $vm = VirtualMachine::where('external_id', $externalId)->firstOrFail();
        $this->assertSame($deployment->id, $vm->iac_deployment_id);
        $this->assertSame($group->id, $vm->vm_group_id);
        $this->assertSame('10.20.1.20', $vm->private_ip);
        $this->assertSame('azure/linux_vm', $vm->metadata['iac_module']);

        $this->actingAs($user)->get(route('opentofu.show', $deployment))
            ->assertOk()
            ->assertSee(route('virtual-machines.show', $vm), false)
            ->assertSee('bi-server', false)
            ->assertSee('bi-ethernet', false)
            ->assertSee('Virtual machine')
            ->assertSee('Network interface');

        $this->actingAs($user)->get(route('virtual-machines.show', $vm))
            ->assertOk()
            ->assertSee('Related infrastructure')
            ->assertSee('prod-app-01-nic')
            ->assertSee('Network interface')
            ->assertSee('bi-ethernet', false)
            ->assertSee(route('opentofu.show', $deployment), false);
    }

    public function test_failed_apply_stores_and_displays_redacted_provider_diagnostics(): void
    {
        $user = $this->userWithPermissions(['iac.view', 'iac.plan', 'iac.apply']);
        $account = $this->cloudAccount($user);
        $deployment = IacDeployment::create([
            'cloud_account_id' => $account->id,
            'name' => 'Failed Azure apply',
            'execution_engine' => 'opentofu',
            'cloud_provider' => 'azure',
            'module_key' => 'core/validation',
            'module_version' => '1.0.0',
            'state_backend_type' => 'local',
            'status' => 'applying',
            'working_directory_key' => fake()->uuid(),
            'inputs' => [],
            'configuration_hash' => str_repeat('e', 64),
            'created_by' => $user->id,
        ]);
        $plan = $deployment->runs()->create([
            'operation' => 'plan', 'status' => 'succeeded', 'approval_status' => 'approved',
            'started_by' => $user->id, 'approved_by' => $user->id, 'approved_at' => now(),
            'configuration_hash' => $deployment->configuration_hash, 'plan_hash' => str_repeat('f', 64),
            'saved_plan_reference' => 'iac-artifact://platform/'.$deployment->working_directory_key.'/runs/plan/tfplan.enc',
            'plan_expires_at' => now()->addHour(),
        ]);
        $apply = $deployment->runs()->create([
            'source_plan_run_id' => $plan->id, 'operation' => 'apply', 'status' => 'queued',
            'started_by' => $user->id, 'configuration_hash' => $deployment->configuration_hash,
            'plan_hash' => $plan->plan_hash,
        ]);
        Http::fake(['*/v1/iac/apply' => Http::response([
            'ok' => false,
            'steps' => ['apply' => ['exit_code' => 1, 'duration_ms' => 1200]],
            'diagnostics' => [[
                'severity' => 'error',
                'summary' => 'Azure virtual machine creation failed',
                'detail' => 'The requested VM size is unavailable. client_secret=must-not-appear',
            ]],
            'error_code' => 'IAC_APPLY_FAILED',
        ])]);

        $outcome = app(IacDeploymentManager::class)->applyQueued($apply);
        $failedRun = $apply->fresh();

        $this->assertFalse($outcome['ok']);
        $this->assertStringContainsString('requested VM size is unavailable', $failedRun->error_summary);
        $this->assertStringNotContainsString('must-not-appear', $failedRun->error_summary);
        $this->assertSame(
            'The requested VM size is unavailable. client_secret=[REDACTED]',
            $failedRun->result['diagnostics'][0]['detail'],
        );

        $this->actingAs($user)->get(route('opentofu.show', $deployment))
            ->assertOk()
            ->assertSee('The requested VM size is unavailable.')
            ->assertSee('The encrypted state was retained.')
            ->assertDontSee('must-not-appear');
    }

    public function test_planner_can_change_vm_size_and_generate_an_immutable_replacement_plan(): void
    {
        $user = $this->userWithPermissions(['iac.view', 'iac.plan']);
        $account = $this->cloudAccount($user);
        $subnetId = '/subscriptions/subscription-id/resourceGroups/rg-network/providers/Microsoft.Network/virtualNetworks/vnet-prod/subnets/workloads';
        $deployment = IacDeployment::create([
            'cloud_account_id' => $account->id,
            'name' => 'Azure resize retry',
            'execution_engine' => 'opentofu',
            'cloud_provider' => 'azure',
            'module_key' => 'azure/linux_vm',
            'module_version' => '1.0.0',
            'state_backend_type' => 'local',
            'status' => 'failed',
            'working_directory_key' => fake()->uuid(),
            'inputs' => [
                'region' => 'uksouth', 'resource_group_name' => 'rg-production',
                'name' => 'prod-app-01', 'size' => 'Standard_B2s', 'image' => 'ubuntu-24.04',
                'subnet_id' => $subnetId, 'ssh_key_reference' => 'platform-automation',
                'associate_public_ip' => false, 'root_volume_gb' => 32, 'tags' => [],
            ],
            'configuration_hash' => str_repeat('1', 64),
            'created_by' => $user->id,
        ]);
        $oldPlan = $deployment->runs()->create([
            'operation' => 'plan', 'status' => 'succeeded', 'approval_status' => 'awaiting_approval',
            'started_by' => $user->id, 'configuration_hash' => $deployment->configuration_hash,
            'plan_hash' => str_repeat('2', 64),
            'saved_plan_reference' => 'iac-artifact://platform/'.$deployment->working_directory_key.'/runs/old/tfplan.enc',
            'plan_expires_at' => now()->addHour(),
        ]);
        Http::fake([
            '*/v1/capabilities/preflight' => Http::response([
                'ok' => true,
                'checks' => [
                    ['key' => 'sku', 'label' => 'VM size placement', 'status' => 'pass', 'message' => 'Available.', 'details' => []],
                    ['key' => 'quota', 'label' => 'Compute quota', 'status' => 'pass', 'message' => 'Quota available.', 'details' => []],
                ],
            ]),
            '*/v1/iac/plan' => Http::response($this->successfulPlan()),
        ]);

        $this->actingAs($user)->get(route('opentofu.show', $deployment))
            ->assertOk()
            ->assertSee('Change and replan')
            ->assertSee('Save &amp; generate replacement plan', false);

        $oldHash = $deployment->configuration_hash;
        $response = $this->actingAs($user)->post(route('opentofu.replan', $deployment), [
            'size' => 'Standard_D2s_v3',
        ]);

        $response->assertRedirect(route('opentofu.show', $deployment))->assertSessionHas('success');
        $deployment->refresh();
        $this->assertSame('Standard_D2s_v3', $deployment->inputs['size']);
        $this->assertNotSame($oldHash, $deployment->configuration_hash);
        $this->assertSame('superseded', $oldPlan->fresh()->approval_status);
        $this->assertDatabaseHas('iac_runs', [
            'iac_deployment_id' => $deployment->id,
            'operation' => 'plan',
            'status' => 'succeeded',
            'approval_status' => 'awaiting_approval',
            'configuration_hash' => $deployment->configuration_hash,
        ]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/capabilities/preflight')
            && $request['size'] === 'Standard_D2s_v3');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/iac/plan')
            && $request['inputs']['size'] === 'Standard_D2s_v3');
    }

    public function test_viewer_cannot_change_and_replan_a_deployment(): void
    {
        $viewer = $this->userWithPermissions(['iac.view']);
        $owner = $this->userWithPermissions(['iac.view', 'iac.plan']);
        $account = $this->cloudAccount($owner);
        $deployment = IacDeployment::create([
            'cloud_account_id' => $account->id, 'name' => 'Protected replan',
            'execution_engine' => 'opentofu', 'cloud_provider' => 'azure',
            'module_key' => 'azure/linux_vm', 'module_version' => '1.0.0',
            'state_backend_type' => 'local', 'status' => 'failed',
            'working_directory_key' => fake()->uuid(), 'inputs' => [],
            'configuration_hash' => str_repeat('3', 64), 'created_by' => $owner->id,
        ]);

        $this->actingAs($viewer)->post(route('opentofu.replan', $deployment), [
            'size' => 'Standard_D2s_v3',
        ])->assertForbidden();
    }

    public function test_operator_can_detect_and_clear_opentofu_drift_without_applying_changes(): void
    {
        Queue::fake();
        $user = $this->userWithPermissions(['iac.view', 'iac.plan']);
        $account = $this->cloudAccount($user);
        $deployment = IacDeployment::create([
            'cloud_account_id' => $account->id,
            'name' => 'Drift-managed deployment',
            'execution_engine' => 'opentofu',
            'cloud_provider' => 'azure',
            'module_key' => 'azure/linux_vm',
            'module_version' => '1.0.0',
            'state_backend_type' => 'local',
            'status' => 'active',
            'working_directory_key' => fake()->uuid(),
            'inputs' => [],
            'configuration_hash' => str_repeat('d', 64),
            'created_by' => $user->id,
        ]);
        IacResource::create([
            'iac_deployment_id' => $deployment->id,
            'address' => 'azurerm_linux_virtual_machine.linux_vm',
            'resource_type' => 'azurerm_linux_virtual_machine',
            'provider_name' => 'azurerm',
            'cloud_provider' => 'azure',
            'display_name' => 'drift-vm',
        ]);
        $steps = [
            'init' => ['exit_code' => 0, 'duration_ms' => 5],
            'fmt' => ['exit_code' => 0, 'duration_ms' => 2],
            'validate' => ['exit_code' => 0, 'duration_ms' => 3],
            'plan' => ['exit_code' => 0, 'duration_ms' => 8],
            'show' => ['exit_code' => 0, 'duration_ms' => 4],
        ];
        Http::fakeSequence()->push([
            'ok' => true,
            'opentofu_version' => '1.12.5',
            'steps' => $steps,
            'diagnostics' => [],
            'plan' => [
                'summary' => ['add' => 0, 'change' => 1, 'destroy' => 0, 'replace' => 0],
                'resources' => [[
                    'address' => 'azurerm_linux_virtual_machine.linux_vm',
                    'type' => 'azurerm_linux_virtual_machine',
                    'action' => 'update',
                    'provider' => 'azurerm',
                    'display_name' => 'linux_vm',
                    'key_changes' => ['size'],
                ]],
                'risk' => ['level' => 'medium', 'reasons' => []],
            ],
            'plan_json_reference' => 'iac-artifact://platform/deployment/runs/drift/plan.json.enc',
            'error_code' => null,
        ])->push([
            'ok' => true,
            'opentofu_version' => '1.12.5',
            'steps' => $steps,
            'diagnostics' => [],
            'plan' => [
                'summary' => ['add' => 0, 'change' => 0, 'destroy' => 0, 'replace' => 0],
                'resources' => [],
                'risk' => ['level' => 'low', 'reasons' => []],
            ],
            'plan_json_reference' => 'iac-artifact://platform/deployment/runs/drift-clear/plan.json.enc',
            'error_code' => null,
        ]);

        $this->actingAs($user)->post(route('opentofu.drift', $deployment))
            ->assertRedirect(route('opentofu.show', $deployment))
            ->assertSessionHas('warning');
        $deployment->refresh();
        $this->assertSame('drifted', $deployment->status);
        $driftRun = $deployment->runs()->where('operation', 'drift')->firstOrFail();
        $this->assertSame(1, $driftRun->change_count);
        $this->assertNull($driftRun->plan_hash);
        $this->assertNull($driftRun->saved_plan_reference);
        Queue::assertNothingPushed();

        $this->actingAs($user)->get(route('opentofu.show', $deployment))
            ->assertOk()
            ->assertSee('Infrastructure drift')
            ->assertSee('Drift detected')
            ->assertSee('This check did not remediate or apply anything.')
            ->assertSee('size');

        $this->actingAs($user)->post(route('opentofu.drift', $deployment))
            ->assertRedirect(route('opentofu.show', $deployment))
            ->assertSessionHas('success');
        $this->assertSame('active', $deployment->fresh()->status);
    }

    public function test_destroy_requires_dedicated_plan_typed_approval_and_exact_saved_apply(): void
    {
        Queue::fake();
        $user = $this->userWithPermissions(['iac.view', 'iac.plan', 'iac.apply', 'iac.destroy']);
        $account = $this->cloudAccount($user);
        $deployment = IacDeployment::create([
            'cloud_account_id' => $account->id,
            'name' => 'Destroy controlled deployment',
            'execution_engine' => 'opentofu',
            'cloud_provider' => 'azure',
            'module_key' => 'azure/linux_vm',
            'module_version' => '1.0.0',
            'state_backend_type' => 'local',
            'status' => 'active',
            'working_directory_key' => fake()->uuid(),
            'inputs' => [],
            'configuration_hash' => str_repeat('e', 64),
            'created_by' => $user->id,
        ]);
        $ownedResource = IacResource::create([
            'iac_deployment_id' => $deployment->id,
            'address' => 'azurerm_linux_virtual_machine.linux_vm',
            'resource_type' => 'azurerm_linux_virtual_machine',
            'provider_name' => 'azurerm',
            'cloud_provider' => 'azure',
        ]);
        $unrelated = IacDeployment::create([
            'cloud_account_id' => $account->id,
            'name' => 'Unrelated deployment',
            'execution_engine' => 'opentofu',
            'cloud_provider' => 'azure',
            'module_key' => 'azure/linux_vm',
            'module_version' => '1.0.0',
            'state_backend_type' => 'local',
            'status' => 'active',
            'working_directory_key' => fake()->uuid(),
            'inputs' => [],
            'configuration_hash' => str_repeat('f', 64),
            'created_by' => $user->id,
        ]);
        $unrelatedResource = IacResource::create([
            'iac_deployment_id' => $unrelated->id,
            'address' => 'azurerm_linux_virtual_machine.unrelated',
            'resource_type' => 'azurerm_linux_virtual_machine',
            'provider_name' => 'azurerm',
            'cloud_provider' => 'azure',
        ]);
        Http::fake([
            '*/v1/iac/destroy-plan' => Http::response([
                'ok' => true,
                'opentofu_version' => '1.12.5',
                'steps' => ['plan' => ['exit_code' => 0, 'duration_ms' => 8]],
                'diagnostics' => [],
                'plan' => [
                    'summary' => ['add' => 0, 'change' => 0, 'destroy' => 1, 'replace' => 0],
                    'resources' => [[
                        'address' => $ownedResource->address,
                        'type' => $ownedResource->resource_type,
                        'action' => 'delete',
                        'provider' => 'azurerm',
                        'display_name' => 'linux_vm',
                        'key_changes' => [],
                    ]],
                    'risk' => ['level' => 'critical', 'reasons' => ['VM will be deleted.']],
                ],
                'plan_hash' => str_repeat('9', 64),
                'saved_plan_reference' => 'iac-artifact://platform/deployment/runs/destroy-plan/tfplan.enc',
                'plan_json_reference' => 'iac-artifact://platform/deployment/runs/destroy-plan/plan.json.enc',
                'error_code' => null,
            ]),
            '*/v1/iac/destroy' => Http::response([
                'ok' => true,
                'opentofu_version' => '1.12.5',
                'steps' => [
                    'apply' => ['exit_code' => 0, 'duration_ms' => 20],
                    'output' => ['exit_code' => 0, 'duration_ms' => 2],
                    'show' => ['exit_code' => 0, 'duration_ms' => 3],
                ],
                'outputs' => [],
                'resources' => [],
                'state_reference' => 'iac-artifact://platform/deployment/state/terraform.tfstate.enc',
                'diagnostics' => [],
                'error_code' => null,
            ]),
        ]);

        $this->actingAs($user)->post(route('opentofu.destroy-plan', $deployment))
            ->assertRedirect(route('opentofu.show', $deployment))
            ->assertSessionHas('warning');
        $plan = $deployment->runs()->where('operation', 'destroy_plan')->firstOrFail();
        $this->assertSame('awaiting_approval', $plan->approval_status);
        $this->assertSame('destroy_planned', $deployment->fresh()->status);

        $this->actingAs($user)->get(route('opentofu.show', $deployment))
            ->assertOk()
            ->assertSee('Saved destroy plan')
            ->assertSee('This operation is permanent.')
            ->assertSee('Approve destroy');

        $this->actingAs($user)->post(route('opentofu.destroy-plans.approve', [$deployment, $plan]), [
            'confirmed_name' => 'wrong name',
        ])->assertSessionHasErrors('confirmed_name');
        Queue::assertNothingPushed();

        $this->actingAs($user)->post(route('opentofu.destroy-plans.approve', [$deployment, $plan]), [
            'confirmed_name' => $deployment->name,
        ])->assertRedirect(route('opentofu.show', $deployment))->assertSessionHas('warning');
        Queue::assertPushed(ApplyIacPlan::class);
        $destroyRun = $deployment->runs()->where('operation', 'destroy')->firstOrFail();
        (new ApplyIacPlan($destroyRun->id))->handle(app(IacDeploymentManager::class));

        $this->assertSame('destroyed', $deployment->fresh()->status);
        $this->assertDatabaseMissing('iac_resources', ['id' => $ownedResource->id]);
        $this->assertDatabaseHas('iac_resources', ['id' => $unrelatedResource->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'iac.destroy.completed']);
    }

    private function userWithPermissions(array $permissions): User
    {
        $role = Role::create([
            'name' => 'iac-web-'.uniqid(),
            'label' => 'IaC web user',
            'permissions' => $permissions,
            'is_system' => false,
        ]);

        return User::factory()->create(['role_id' => $role->id, 'active' => true]);
    }

    private function cloudAccount(User $user): CloudAccount
    {
        return CloudAccount::create([
            'name' => 'Frontend Azure',
            'provider' => 'azure',
            'tenant_id' => 'tenant-id',
            'subscription_id' => 'subscription-id',
            'client_id' => 'client-id',
            'credentials' => ['client_secret' => 'secret'],
            'settings' => [],
            'enabled' => true,
            'created_by' => $user->id,
        ]);
    }

    private function successfulValidation(): array
    {
        $step = ['exit_code' => 0, 'duration_ms' => 5, 'timed_out' => false, 'cancelled' => false, 'output_truncated' => false];

        return [
            'ok' => true,
            'opentofu_version' => '1.12.5',
            'steps' => ['init' => $step, 'fmt' => $step, 'validate' => $step],
            'diagnostics' => [],
            'error_code' => null,
        ];
    }

    private function successfulPlan(): array
    {
        return [
            ...$this->successfulValidation(),
            'steps' => [
                ...$this->successfulValidation()['steps'],
                'plan' => ['exit_code' => 0, 'duration_ms' => 8, 'timed_out' => false, 'cancelled' => false, 'output_truncated' => false],
                'show' => ['exit_code' => 0, 'duration_ms' => 4, 'timed_out' => false, 'cancelled' => false, 'output_truncated' => false],
            ],
            'plan' => [
                'summary' => ['add' => 0, 'change' => 0, 'destroy' => 0, 'replace' => 0],
                'resources' => [],
                'risk' => ['level' => 'low', 'reasons' => []],
            ],
            'plan_hash' => str_repeat('b', 64),
            'saved_plan_reference' => 'iac-artifact://platform/deployment/runs/run/tfplan.enc',
            'plan_json_reference' => 'iac-artifact://platform/deployment/runs/run/plan.json.enc',
        ];
    }
}
