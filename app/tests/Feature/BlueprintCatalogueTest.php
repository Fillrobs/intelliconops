<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\BuildPreflight;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BlueprintCatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalogue_is_directly_below_overview_in_sidebar(): void
    {
        [$admin] = $this->catalogueFixture();

        $this->actingAs($admin)->get(route('catalogue.index'))
            ->assertOk()
            ->assertSeeInOrder(['Overview', 'Catalogue', 'Virtual machines']);
    }

    public function test_catalogue_admin_assigns_a_published_blueprint_to_group_roles(): void
    {
        [$admin, $owner, $member, $group, $blueprint] = $this->catalogueFixture();

        $this->actingAs($admin)->put(route('catalogue.admin.update', $blueprint), [
            'groups' => [
                $group->id => [
                    'enabled' => '1',
                    'roles' => [GroupRole::Owner->value],
                ],
            ],
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('blueprint_group_access', [
            'blueprint_id' => $blueprint->id,
            'vm_group_id' => $group->id,
        ]);
        $this->actingAs($owner)->get(route('catalogue.index'))
            ->assertOk()
            ->assertSee('Published test service')
            ->assertSee('Request');
        $this->actingAs($owner)->get(route('groups.show', $group))
            ->assertOk()
            ->assertSee('Allowed published Blueprints')
            ->assertSee('Published test service');
        $this->actingAs($owner)->get(route('blueprints.studio', $blueprint))
            ->assertOk()
            ->assertSee('Request from blueprint');

        $this->actingAs($member)->get(route('catalogue.index'))
            ->assertOk()
            ->assertDontSee('Published test service');
        $this->actingAs($member)->get(route('virtual-machines.create', ['blueprint' => $blueprint->name]))
            ->assertForbidden();
    }

    public function test_catalogue_request_form_preselects_the_authorised_group_and_maps_provider_native_defaults(): void
    {
        [$admin, $owner, , $group, $blueprint] = $this->catalogueFixture();
        $blueprint->update([
            'defaults' => [
                'image' => 'ubuntu-24.04',
                'instance_type' => 't4g.nano',
                'root_volume_gb' => 16,
                'associate_public_ip' => false,
            ],
        ]);
        $blueprint->groupAccesses()->create([
            'vm_group_id' => $group->id,
            'allowed_roles' => [GroupRole::Owner->value],
        ]);

        $this->actingAs($owner)->get(route('virtual-machines.create.by-provider', [
            'provider' => 'mock',
            'blueprint' => $blueprint->name,
            'group' => $group->id,
        ]))->assertOk()
            ->assertSee('Blueprint: Published test service')
            ->assertSee('data-current-size="t4g.nano"', false)
            ->assertSee('value="16"', false)
            ->assertSee('value="'.$group->id.'"', false);
    }

    public function test_aws_catalogue_request_uses_approved_image_key_and_rejects_ami_ids(): void
    {
        [$admin, $owner, , $group, $blueprint] = $this->catalogueFixture();
        $group->cloudAccount->update([
            'provider' => 'aws',
            'settings' => [
                'aws_workload_security_group_id' => 'sg-0123456789abcdef0',
                'connectivity_config' => ['key_name' => 'blueprint-key'],
            ],
        ]);
        $blueprint->update([
            'provider' => 'aws',
            'defaults' => ['image' => 'ubuntu-24.04'],
            'workflow_definition' => ['steps' => [[
                'type' => 'opentofu',
                'config' => [
                    'module_key' => 'aws/linux_vm',
                    'module_version' => '1.0.0',
                    'inputs' => ['image' => '{{ blueprint.image }}'],
                ],
            ]]],
        ]);
        $blueprint->publishVersion('AWS catalogue release.', $admin->id);
        $blueprint->groupAccesses()->create([
            'vm_group_id' => $group->id,
            'allowed_roles' => [GroupRole::Owner->value],
        ]);

        $this->actingAs($owner)->get(route('virtual-machines.create', ['blueprint' => $blueprint->name]))
            ->assertOk()
            ->assertSee('id="image_field" value="ubuntu-24.04"', false)
            ->assertSee('const usesControlledAwsImage = true;', false);

        Http::fake(['*/v1/capabilities/preflight' => Http::response(['ok' => true, 'checks' => []])]);
        $this->actingAs($owner)->postJson(route('groups.preflight', $group), [
            'blueprint_id' => $blueprint->id,
            'size' => 't4g.nano',
            'image' => 'ubuntu-24.04',
            'subnet_id' => 'subnet-12345678',
        ])->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/capabilities/preflight')
            && $request['security_group_id'] === 'sg-0123456789abcdef0'
            && $request['key_name'] === 'blueprint-key');

        Queue::fake();
        $this->actingAs($owner)->post(route('virtual-machines.store'), [
            'vm_group_id' => $group->id,
            'blueprint_id' => $blueprint->id,
            'name' => 'catalogue-test',
            'size' => 't4g.nano',
            'image' => 'ami-0a1212a771d1c046f',
            'os_disk_gb' => 16,
            'subnet_id' => 'subnet-12345678',
        ])->assertSessionHasErrors('image');
        $this->assertDatabaseCount('virtual_machines', 0);
        $this->assertDatabaseCount('provisioning_jobs', 0);
        Queue::assertNothingPushed();

        VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $group->cloud_account_id,
            'owner_user_id' => $owner->id,
            'name' => 'catalogue-test',
            'provider' => 'aws',
            'status' => 'error',
            'region' => $group->region,
            'resource_group_name' => $group->resource_group_name,
            'size' => 't4g.nano',
            'image' => 'ami-0a1212a771d1c046f',
            'os_disk_gb' => 16,
        ]);
        $this->mock(BuildPreflight::class)->shouldReceive('ensurePasses')->once()->andReturn(['ok' => true]);
        $this->actingAs($owner)->post(route('virtual-machines.store'), [
            'vm_group_id' => $group->id,
            'blueprint_id' => $blueprint->id,
            'name' => 'catalogue-test',
            'size' => 't4g.nano',
            'image' => 'ubuntu-24.04',
            'os_disk_gb' => 16,
            'subnet_id' => 'subnet-12345678',
        ])->assertSessionHasErrors('name');
        $this->assertDatabaseCount('provisioning_jobs', 0);
        Queue::assertNothingPushed();
    }

    public function test_access_changes_control_visibility_and_are_enforced_on_submission(): void
    {
        [$admin, $owner, $member, $group, $blueprint] = $this->catalogueFixture();
        $assignment = ['groups' => [$group->id => [
            'enabled' => '1',
            'roles' => [GroupRole::Owner->value, GroupRole::Member->value],
        ]]];

        $this->actingAs($member)->get(route('catalogue.admin'))->assertForbidden();
        $this->actingAs($member)->put(route('catalogue.admin.update', $blueprint), $assignment)->assertForbidden();
        $this->actingAs($admin)->put(route('catalogue.admin.update', $blueprint), $assignment)->assertSessionHasNoErrors();
        $this->actingAs($member)->get(route('catalogue.index'))->assertSee('Published test service');

        $assignment['groups'][$group->id]['roles'] = [GroupRole::Owner->value];
        $this->actingAs($admin)->put(route('catalogue.admin.update', $blueprint), $assignment)->assertSessionHasNoErrors();
        $this->flushSession();
        $this->actingAs($member)->get(route('catalogue.index'))->assertDontSee('Published test service');

        Queue::fake();
        $this->actingAs($member)->post(route('virtual-machines.store'), [
            'vm_group_id' => $group->id,
            'blueprint_id' => $blueprint->id,
            'name' => 'catalogue-test',
            'size' => 'test-size',
            'image' => 'test-image',
            'os_disk_gb' => 16,
        ])->assertSessionHasErrors('vm_group_id');
        $this->assertDatabaseCount('virtual_machines', 0);
        Queue::assertNothingPushed();

        $this->actingAs($admin)->put(route('catalogue.admin.update', $blueprint), [])->assertSessionHasNoErrors();
        $this->flushSession();
        $this->actingAs($owner)->get(route('catalogue.index'))->assertDontSee('Published test service');
        $this->assertDatabaseMissing('blueprint_group_access', ['blueprint_id' => $blueprint->id, 'vm_group_id' => $group->id]);
    }

    public function test_invalid_access_changes_do_not_remove_existing_assignments(): void
    {
        [$admin, , , $group, $blueprint] = $this->catalogueFixture();
        $blueprint->groupAccesses()->create([
            'vm_group_id' => $group->id,
            'allowed_roles' => [GroupRole::Owner->value],
        ]);

        $this->actingAs($admin)->from(route('catalogue.admin'))
            ->put(route('catalogue.admin.update', $blueprint), [
                'access_blueprint_id' => $blueprint->id,
                'groups' => [$group->id => ['enabled' => '1']],
            ])->assertSessionHasErrors("groups.{$group->id}.roles");
        $this->assertSame([GroupRole::Owner->value], $blueprint->groupAccesses()->firstOrFail()->allowed_roles);

        $group->cloudAccount->update(['enabled' => false]);
        $this->actingAs($admin)->from(route('catalogue.admin'))
            ->put(route('catalogue.admin.update', $blueprint), [
                'groups' => [$group->id => ['enabled' => '1', 'roles' => [GroupRole::Member->value]]],
            ])->assertSessionHasErrors('groups');
        $this->assertSame([GroupRole::Owner->value], $blueprint->groupAccesses()->firstOrFail()->allowed_roles);
    }

    /** @return array{User, User, User, VmGroup, Blueprint} */
    private function catalogueFixture(): array
    {
        $roles = Role::where('is_system', true)->pluck('id', 'name');
        $admin = User::factory()->create(['role_id' => $roles['administrator']]);
        $owner = User::factory()->create(['role_id' => $roles['vm_owner']]);
        $member = User::factory()->create(['role_id' => $roles['vm_group_member']]);
        $account = CloudAccount::create([
            'name' => 'Catalogue cloud',
            'provider' => 'mock',
            'enabled' => true,
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Catalogue group',
            'slug' => 'catalogue-group',
            'owner_user_id' => $owner->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'catalogue',
        ]);
        $group->members()->sync([
            $owner->id => ['role' => GroupRole::Owner->value],
            $member->id => ['role' => GroupRole::Member->value],
        ]);
        $blueprint = Blueprint::create([
            'name' => 'published-test-service',
            'label' => 'Published test service',
            'category' => 'Compute',
            'provider' => 'mock',
            'version' => '1.0.0',
            'status' => 'draft',
            'schema' => ['type' => 'object', 'properties' => [
                'image' => ['type' => 'string'],
                'instance_type' => ['type' => 'string'],
                'root_volume_gb' => ['type' => 'integer'],
                'associate_public_ip' => ['type' => 'boolean'],
            ]],
            'defaults' => [],
            'workflow_definition' => null,
        ]);
        $blueprint->publishVersion('Initial catalogue release.', $admin->id);

        return [$admin, $owner, $member, $group, $blueprint->fresh()];
    }
}
