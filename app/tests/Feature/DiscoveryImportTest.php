<?php

namespace Tests\Feature;

use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\CloudWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DiscoveryImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_aws_discovery_sends_the_selected_accounts_roles_anywhere_settings(): void
    {
        $settings = [
            'aws_default_region' => 'eu-west-2',
            'aws_role_arn' => 'arn:aws:iam::123456789012:role/discovery',
            'aws_trust_anchor_arn' => 'arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/test',
            'aws_profile_arn' => 'arn:aws:rolesanywhere:eu-west-2:123456789012:profile/test',
        ];
        $account = new CloudAccount(['provider' => 'aws', 'settings' => $settings]);
        Http::fake([
            '*' => Http::response(['ok' => true, 'resources' => []]),
        ]);

        $result = app(CloudWorker::class)->discover($account);

        $this->assertTrue($result['ok']);
        Http::assertSent(fn ($request) => $request['provider'] === 'aws'
            && $request['region'] === 'eu-west-2'
            && $request['credentials'] === [
                'aws_role_arn' => $settings['aws_role_arn'],
                'aws_trust_anchor_arn' => $settings['aws_trust_anchor_arn'],
                'aws_profile_arn' => $settings['aws_profile_arn'],
            ]);
    }

    public function test_import_fails_closed_without_a_vm_group(): void
    {
        $admin = $this->administrator();
        $account = CloudAccount::create([
            'name' => 'Azure No Group',
            'provider' => 'azure',
            'enabled' => true,
            'created_by' => $admin->id,
        ]);

        // The group guard runs before discovery, so the worker is never called.
        $this->mock(CloudWorker::class, fn ($mock) => $mock->shouldNotReceive('discover'));

        $this->actingAs($admin)
            ->from(route('discovery.index'))
            ->post(route('discovery.import'), ['cloud_account_id' => $account->id])
            ->assertRedirect(route('discovery.index'))
            ->assertSessionHas('error', fn (string $value) => str_contains($value, 'no VM group'));

        $this->assertSame(0, VirtualMachine::query()->count());
    }

    public function test_import_imports_discovered_vms_into_the_account_group(): void
    {
        $admin = $this->administrator();
        $account = CloudAccount::create([
            'name' => 'Azure With Group',
            'provider' => 'azure',
            'enabled' => true,
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Azure Group',
            'slug' => 'azure-group',
            'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'NetworkWatcherRG',
        ]);

        $this->mock(CloudWorker::class, function ($mock) use ($account) {
            $mock->shouldReceive('discover')
                ->once()
                ->withArgs(fn (CloudAccount $arg) => $arg->id === $account->id)
                ->andReturn([
                    'ok' => true,
                    'total_discovered' => 1,
                    'resources' => [[
                        'resource_type' => 'virtual_machine',
                        'name' => 'intelliconops-wg-router',
                        'external_id' => '/subscriptions/x/resourceGroups/NetworkWatcherRG/providers/Microsoft.Compute/virtualMachines/intelliconops-wg-router',
                        'status' => 'running',
                        'size' => 'Standard_D2as_v4',
                        'private_ip' => '10.0.0.100',
                        'public_ip' => '203.0.113.144',
                        'region' => 'uksouth',
                        'resource_group' => 'NetworkWatcherRG',
                    ]],
                ]);
        });

        $this->actingAs($admin)
            ->from(route('discovery.index'))
            ->post(route('discovery.import'), ['cloud_account_id' => $account->id])
            ->assertRedirect(route('discovery.index'))
            ->assertSessionHas('success');

        $vm = VirtualMachine::query()->firstOrFail();
        $this->assertSame($group->id, $vm->vm_group_id);
        $this->assertSame($account->id, $vm->cloud_account_id);
        $this->assertSame($admin->id, $vm->owner_user_id);
        $this->assertSame('imported', $vm->origin);
        $this->assertSame('azure', $vm->provider);
        $this->assertSame('NetworkWatcherRG', $vm->resource_group_name);
    }

    public function test_inventory_resync_imports_current_vms_and_marks_missing_vms_removed(): void
    {
        $admin = $this->administrator();
        $account = CloudAccount::create([
            'name' => 'AWS Test',
            'provider' => 'aws',
            'settings' => ['aws_default_region' => 'eu-west-2'],
            'enabled' => true,
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'AWS Group',
            'slug' => 'aws-group',
            'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id,
            'region' => 'eu-west-2',
            'resource_group_name' => 'vpc-demo',
        ]);
        $stale = VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $admin->id,
            'name' => 'intelliconops-wg-router',
            'provider' => 'aws',
            'external_id' => 'i-old',
            'status' => 'stopped',
            'origin' => 'imported',
            'region' => 'eu-west-2',
            'resource_group_name' => 'vpc-demo',
            'size' => 't4g.nano',
            'image' => 'ami-old',
            'os_disk_gb' => 8,
            'private_ip' => '10.0.0.9',
            'public_ip' => '198.51.100.9',
        ]);

        $this->mock(CloudWorker::class, function ($mock) use ($account) {
            $mock->shouldReceive('discover')
                ->twice()
                ->withArgs(fn (CloudAccount $arg) => $arg->id === $account->id)
                ->andReturn([
                    'ok' => true,
                    'total_discovered' => 2,
                    'resources' => [[
                        'resource_type' => 'virtual_machine',
                        'name' => 'intelliconops-wg-router',
                        'external_id' => 'i-0e9a4816e2be4abda',
                        'status' => 'running',
                        'size' => 't4g.nano',
                        'private_ip' => '10.20.0.10',
                        'public_ip' => '198.51.100.70',
                        'region' => 'eu-west-2',
                        'resource_group' => 'vpc-demo',
                    ], [
                        'resource_type' => 'virtual_machine',
                        'name' => 'intelliconops-wg-router',
                        'external_id' => 'i-terminated',
                        'status' => 'terminated',
                        'region' => 'eu-west-2',
                        'resource_group' => 'vpc-demo',
                    ]],
                ]);
        });

        $this->actingAs($admin)
            ->from(route('virtual-machines.index'))
            ->post(route('virtual-machines.resync'))
            ->assertRedirect(route('virtual-machines.index'))
            ->assertSessionHas('success', fn (string $message) => str_contains($message, '2 added')
                && str_contains($message, '1 removed'));

        $stale->refresh();
        $this->assertSame('removed', $stale->status);
        $this->assertNull($stale->private_ip);
        $this->assertNull($stale->public_ip);
        $this->assertDatabaseHas('virtual_machines', [
            'cloud_account_id' => $account->id,
            'external_id' => 'i-0e9a4816e2be4abda',
            'status' => 'running',
            'public_ip' => '198.51.100.70',
        ]);

        $this->actingAs($admin)
            ->post(route('virtual-machines.resync'))
            ->assertRedirect(route('virtual-machines.index'))
            ->assertSessionHas('success', fn (string $message) => str_contains($message, '0 added')
                && str_contains($message, '0 removed'));

        $this->assertSame(3, $account->virtualMachines()->where('name', 'intelliconops-wg-router')->count());
        $this->assertDatabaseHas('virtual_machines', [
            'cloud_account_id' => $account->id,
            'external_id' => 'i-terminated',
            'status' => 'terminated',
        ]);
    }

    public function test_failed_inventory_discovery_does_not_mark_existing_vms_removed(): void
    {
        $admin = $this->administrator();
        $account = CloudAccount::create([
            'name' => 'AWS Unavailable',
            'provider' => 'aws',
            'enabled' => true,
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Unavailable AWS Group',
            'slug' => 'unavailable-aws-group',
            'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id,
            'region' => 'eu-west-2',
            'resource_group_name' => 'vpc-demo',
        ]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $admin->id,
            'name' => 'keep-this-vm',
            'provider' => 'aws',
            'external_id' => 'i-keep',
            'status' => 'stopped',
            'origin' => 'imported',
            'region' => 'eu-west-2',
            'resource_group_name' => 'vpc-demo',
            'size' => 't4g.nano',
            'image' => 'ami-test',
            'os_disk_gb' => 8,
        ]);

        $this->mock(CloudWorker::class, fn ($mock) => $mock->shouldReceive('discover')->once()->andReturn([
            'ok' => false,
            'resources' => [],
            'error' => 'AWS credentials unavailable',
        ]));

        $this->actingAs($admin)
            ->from(route('virtual-machines.index'))
            ->post(route('virtual-machines.resync'))
            ->assertRedirect(route('virtual-machines.index'))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'AWS credentials unavailable'));

        $this->assertSame('stopped', $vm->fresh()->status);
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
    }
}
