<?php

namespace Database\Seeders;

use App\Enums\GroupRole;
use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Models\VmGroup;
use Illuminate\Database\Seeder;
use RuntimeException;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $password = env('SEED_PASSWORD');
        if (! is_string($password) || trim($password) === '') {
            throw new RuntimeException('Set a unique SEED_PASSWORD before seeding demo accounts.');
        }

        // Look up roles from the database (created by migration)
        $roleNames = ['administrator', 'vm_owner', 'vm_group_member', 'vm_viewer'];
        $roles = Role::whereIn('name', $roleNames)->pluck('id', 'name');

        $users = collect([
            ['administrator', 'IntelliconOps Administrator', 'admin@intelliconops.test'],
            ['vm_owner', 'VM Owner', 'owner@intelliconops.test'],
            ['vm_group_member', 'VM Group Member', 'member@intelliconops.test'],
            ['vm_viewer', 'VM Viewer', 'viewer@intelliconops.test'],
        ])->mapWithKeys(function (array $item) use ($password, $roles) {
            [$roleName, $name, $email] = $item;
            $user = User::updateOrCreate(['email' => $email], [
                'name' => $name,
                'password' => $password,
                'role_id' => $roles[$roleName],
                'active' => true,
                'is_elevation_approver' => $roleName === 'administrator',
                'email_verified_at' => now(),
            ]);

            return [$roleName => $user];
        });

        $account = CloudAccount::updateOrCreate(
            ['provider' => 'mock', 'name' => 'Local simulator'],
            ['created_by' => $users['administrator']->id, 'enabled' => true]
        );

        $group = VmGroup::query()
            ->whereIn('slug', ['test-group', 'science-platform'])
            ->first() ?? new VmGroup;

        $group->fill([
            'name' => 'Test Group',
            'slug' => 'test-group',
            'description' => 'Safe local demonstration group using the simulated cloud provider.',
            'owner_user_id' => $users['vm_owner']->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-test-group-dev',
            'monthly_budget' => 250,
        ])->save();

        $group->virtualMachines()
            ->where('resource_group_name', 'rg-science-platform-dev')
            ->update(['resource_group_name' => 'rg-test-group-dev']);

        $group->members()->sync([
            $users['administrator']->id => ['role' => GroupRole::Owner->value],
            $users['vm_owner']->id => ['role' => GroupRole::Owner->value],
            $users['vm_group_member']->id => ['role' => GroupRole::Member->value],
            $users['vm_viewer']->id => ['role' => GroupRole::Viewer->value],
        ]);
    }
}
