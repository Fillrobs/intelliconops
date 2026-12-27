<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\WorkerExecutionGrantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VmConsoleGrantTest extends TestCase
{
    use RefreshDatabase;

    public function test_console_grant_is_scoped_single_use_and_requires_console_authority(): void
    {
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $account = CloudAccount::create([
            'name' => 'Console account',
            'provider' => 'aws',
            'enabled' => true,
            'credentials' => [],
            'created_by' => $user->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Console group',
            'slug' => 'console-grant-group',
            'owner_user_id' => $user->id,
            'cloud_account_id' => $account->id,
            'region' => 'eu-west-2',
            'resource_group_name' => 'console',
        ]);
        $group->members()->attach($user, ['role' => GroupRole::Owner->value]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $user->id,
            'name' => 'console-target',
            'provider' => 'aws',
            'status' => 'running',
            'external_id' => 'i-console-target',
            'region' => 'eu-west-2',
            'resource_group_name' => 'console',
            'size' => 't3.micro',
            'image' => 'ubuntu-24.04',
            'os_disk_gb' => 32,
            'private_ip' => '192.0.2.50',
        ]);

        $response = $this->actingAs($user)->postJson(route('virtual-machines.console.grant', $vm))
            ->assertOk()
            ->assertHeader('Cache-Control')
            ->json();
        app(WorkerExecutionGrantService::class)->consume($response['grant']);
        $this->assertDatabaseHas('worker_execution_grants', [
            'endpoint' => '/v1/console/ws',
            'authority' => 'standalone',
        ]);
        try {
            app(WorkerExecutionGrantService::class)->consume($response['grant']);
            $this->fail('Expected a consumed console grant to be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $viewerRole = Role::create([
            'name' => 'console-viewer',
            'label' => 'Console Viewer',
            'permissions' => ['virtual_machines.view'],
            'is_system' => false,
        ]);
        $viewer = User::factory()->create(['role_id' => $viewerRole->id]);
        $group->members()->attach($viewer, ['role' => GroupRole::Member->value]);
        $this->actingAs($viewer)->postJson(route('virtual-machines.console.grant', $vm))->assertForbidden();
    }
}
