<?php

namespace Tests\Feature;

use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleHierarchyTest extends TestCase
{
    use RefreshDatabase;

    public function test_effective_permissions_include_direct_group_and_all_parent_group_roles(): void
    {
        $directRole = $this->role('direct-auditor', ['costs.view']);
        $childRole = $this->role('child-builder', ['virtual_machines.create']);
        $parentRole = $this->role('parent-approver', ['jobs.approve']);
        $rootRole = $this->role('root-health', ['health.view']);

        $root = $this->group('root', $rootRole);
        $parent = $this->group('parent', $parentRole, $root);
        $child = $this->group('child', $childRole, $parent);
        $user = User::factory()->create(['role_id' => $directRole->id]);
        $child->users()->attach($user);

        $user->refresh();

        $this->assertEqualsCanonicalizing([
            'costs.view',
            'virtual_machines.create',
            'jobs.approve',
            'health.view',
        ], $user->effectivePermissions());
        $this->assertTrue($user->hasPermission('jobs.approve'));

        $sources = collect($user->permissionResolution()['sources']);
        $this->assertSame('direct_group', $sources->firstWhere('group', 'child')['type']);
        $this->assertSame(1, $sources->firstWhere('group', 'parent')['depth']);
        $this->assertSame(2, $sources->firstWhere('group', 'root')['depth']);
    }

    public function test_an_inactive_parent_cuts_off_its_inheritance_branch(): void
    {
        $directRole = $this->role('basic', ['costs.view']);
        $childRole = $this->role('active-child', ['virtual_machines.create']);
        $parentRole = $this->role('inactive-parent', ['jobs.approve']);
        $rootRole = $this->role('active-root', ['health.view']);

        $root = $this->group('root-inactive-test', $rootRole);
        $parent = $this->group('parent-inactive-test', $parentRole, $root, false);
        $child = $this->group('child-inactive-test', $childRole, $parent);
        $user = User::factory()->create(['role_id' => $directRole->id]);
        $child->users()->attach($user);

        $user->refresh();

        $this->assertTrue($user->hasPermission('virtual_machines.create'));
        $this->assertFalse($user->hasPermission('jobs.approve'));
        $this->assertFalse($user->hasPermission('health.view'));
    }

    public function test_group_update_rejects_a_parent_cycle(): void
    {
        $adminRole = Role::where('name', 'administrator')->firstOrFail();
        $role = $this->role('cycle-role', ['costs.view']);
        $admin = User::factory()->create(['role_id' => $adminRole->id]);
        $root = $this->group('cycle-root', $role);
        $child = $this->group('cycle-child', $role, $root);

        $this->actingAs($admin)->put(route('rbac-groups.update', $root), [
            'name' => $root->name,
            'description' => $root->description,
            'role_id' => $role->id,
            'parent_id' => $child->id,
            'user_ids' => [],
            'vm_group_ids' => [],
        ])->assertSessionHasErrors('parent_id');

        $this->assertNull($root->fresh()->parent_id);
    }

    public function test_permissions_audit_endpoint_explains_group_diff_and_is_admin_only(): void
    {
        $adminRole = Role::where('name', 'administrator')->firstOrFail();
        $directRole = $this->role('audit-direct', ['virtual_machines.view']);
        $childRole = $this->role('audit-child', ['costs.view']);
        $parentRole = $this->role('audit-parent', ['jobs.approve']);
        $admin = User::factory()->create(['role_id' => $adminRole->id]);
        $user = User::factory()->create(['role_id' => $directRole->id]);
        $parent = $this->group('audit-parent-group', $parentRole);
        $child = $this->group('audit-child-group', $childRole, $parent);
        $child->users()->attach($user);

        $url = route('users.permissions-audit', $user);

        $this->actingAs($user)->getJson($url)->assertForbidden();
        $this->actingAs($admin)->getJson($url)
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('grants_all', false)
            ->assertJsonFragment(['type' => 'parent_group', 'group' => 'audit-parent-group'])
            ->assertJsonPath('diff.granted_by_groups.0', 'costs.view')
            ->assertJsonPath('diff.granted_by_groups.1', 'jobs.approve')
            ->assertJsonPath('diff.direct_role_only.0', 'virtual_machines.view');
    }

    private function role(string $name, array $permissions): Role
    {
        return Role::create([
            'name' => $name,
            'label' => (string) str($name)->replace('-', ' ')->title(),
            'permissions' => $permissions,
            'is_system' => false,
        ]);
    }

    private function group(
        string $slug,
        Role $role,
        ?RbacGroup $parent = null,
        bool $active = true,
    ): RbacGroup {
        return RbacGroup::create([
            'name' => (string) str($slug)->replace('-', ' ')->title(),
            'slug' => $slug,
            'role_id' => $role->id,
            'parent_id' => $parent?->id,
            'is_active' => $active,
        ]);
    }
}
