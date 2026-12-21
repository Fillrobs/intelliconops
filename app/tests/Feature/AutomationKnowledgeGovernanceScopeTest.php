<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\AutomationKnowledgeRetriever;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AutomationKnowledgeGovernanceScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_captures_controlled_type_owner_validity_and_overlay_scope_in_the_revision(): void
    {
        $admin = $this->administrator();
        $group = $this->group('Platform engineering', 'platform-engineering');

        $this->actingAs($admin)->post(route('automation-knowledge.store'), [
            'title' => 'Platform engineering deployment standard',
            'category' => 'Deployment standard',
            'source_type' => 'security_policy',
            'owner_user_id' => $admin->id,
            'rbac_group_id' => $group->id,
            'valid_from' => now()->addHour()->format('Y-m-d H:i:s'),
            'valid_until' => now()->addMonth()->format('Y-m-d H:i:s'),
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => 'deployment, private-network',
            'content' => 'Platform engineering workloads use private networking and approved deployment modules.',
        ])->assertRedirect();

        $source = AutomationKnowledgeSource::with('currentRevision')->firstOrFail();
        $this->assertSame('security_policy', $source->source_type);
        $this->assertSame($admin->id, $source->owner_user_id);
        $this->assertSame($group->id, $source->rbac_group_id);
        $this->assertSame($source->source_type, $source->currentRevision->source_type);
        $this->assertSame($source->owner_user_id, $source->currentRevision->owner_user_id);
        $this->assertSame($source->rbac_group_id, $source->currentRevision->rbac_group_id);
        $this->assertSame($source->valid_from->toDateTimeString(), $source->currentRevision->valid_from->toDateTimeString());
        $this->assertSame($source->valid_until->toDateTimeString(), $source->currentRevision->valid_until->toDateTimeString());

        $this->actingAs($admin)->get(route('automation-knowledge.index'))
            ->assertOk()
            ->assertSee('Security policy')
            ->assertSee('Platform engineering')
            ->assertSee('The named owner is responsible for accuracy and freshness.');
    }

    public function test_overlay_retrieval_requires_read_permission_effective_membership_and_explicit_scope(): void
    {
        $admin = $this->administrator();
        $readerRole = Role::create([
            'name' => 'knowledge_reader',
            'label' => 'Knowledge reader',
            'description' => 'Reads governed knowledge in an assigned scope.',
            'permissions' => ['knowledge.read'],
            'is_system' => false,
        ]);
        $parent = $this->group('Engineering', 'engineering', $readerRole);
        $child = $this->group('Platform', 'platform', $readerRole, $parent);
        $sibling = $this->group('Data', 'data', $readerRole, $parent);
        $reader = User::factory()->create(['role_id' => $readerRole->id]);
        $reader->rbacGroups()->attach($child);
        $viewer = User::factory()->create();

        $global = $this->source($admin, 'Global baseline', 'global baseline guidance', null);
        $parentOverlay = $this->source($admin, 'Engineering overlay', 'engineering overlay guidance', $parent);
        $siblingOverlay = $this->source($admin, 'Data overlay', 'data overlay guidance', $sibling);
        $retriever = app(AutomationKnowledgeRetriever::class);

        $this->assertSame(
            [$global->id],
            $retriever->retrieve('guidance', 'azure', 'linux', user: $reader)->pluck('id')->all(),
        );
        $this->assertEqualsCanonicalizing(
            [$global->id, $parentOverlay->id],
            $retriever->retrieve('guidance', 'azure', 'linux', user: $reader, rbacGroupId: $parent->id)->pluck('id')->all(),
        );
        $this->assertSame(
            [$global->id],
            $retriever->retrieve('guidance', 'azure', 'linux', user: $reader, rbacGroupId: $sibling->id)->pluck('id')->all(),
        );
        $this->assertSame(
            [],
            $retriever->retrieve('guidance', 'azure', 'linux', user: $viewer)->pluck('id')->all(),
        );
        $this->assertSame(
            [$global->id],
            $retriever->retrieve('guidance', 'azure', 'linux', user: $admin)->pluck('id')->all(),
        );
        $this->assertEqualsCanonicalizing(
            [$global->id, $siblingOverlay->id],
            $retriever->retrieve('guidance', 'azure', 'linux', user: $admin, rbacGroupId: $sibling->id)->pluck('id')->all(),
        );
    }

    public function test_future_expired_and_inactive_overlay_revisions_are_filtered_before_ranking(): void
    {
        $admin = $this->administrator();
        $group = $this->group('Operations', 'operations');
        $active = $this->source($admin, 'Current standard', 'current lifecycle guidance', null);
        $this->source($admin, 'Future standard', 'future lifecycle guidance', null, now()->addDay(), null);
        $this->source($admin, 'Expired standard', 'expired lifecycle guidance', null, null, now()->subMinute());
        $inactiveOverlay = $this->source($admin, 'Inactive overlay', 'inactive lifecycle guidance', $group);
        $group->update(['is_active' => false]);

        $results = app(AutomationKnowledgeRetriever::class)->retrieve(
            'lifecycle guidance',
            'azure',
            'linux',
            user: $admin,
            rbacGroupId: $group->id,
        );

        $this->assertSame([$active->id], $results->pluck('id')->all());
        $this->assertNotContains($inactiveOverlay->id, $results->pluck('id')->all());
    }

    public function test_invalid_validity_window_and_expired_approval_fail_closed(): void
    {
        $admin = $this->administrator();

        $this->actingAs($admin)->post(route('automation-knowledge.store'), [
            'title' => 'Invalid validity standard',
            'category' => 'Test standard',
            'source_type' => 'manual_standard',
            'owner_user_id' => $admin->id,
            'valid_from' => now()->addDay()->format('Y-m-d H:i:s'),
            'valid_until' => now()->format('Y-m-d H:i:s'),
            'provider' => 'azure',
            'os_family' => 'linux',
            'content' => 'This source has an invalid validity interval and must be rejected.',
        ])->assertSessionHasErrors('valid_until');

        $expired = $this->source($admin, 'Expired review source', 'expired approval guidance', null, null, now()->subMinute(), false);
        $this->actingAs($admin)
            ->post(route('automation-knowledge.toggle', $expired))
            ->assertSessionHasErrors('valid_until');
        $this->assertFalse($expired->fresh()->is_approved);
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
    }

    private function group(string $name, string $slug, ?Role $role = null, ?RbacGroup $parent = null): RbacGroup
    {
        return RbacGroup::create([
            'name' => $name,
            'slug' => $slug,
            'description' => $name.' knowledge scope.',
            'role_id' => ($role ?? Role::where('name', 'administrator')->firstOrFail())->id,
            'parent_id' => $parent?->id,
            'is_active' => true,
        ]);
    }

    private function source(
        User $owner,
        string $title,
        string $content,
        ?RbacGroup $group,
        mixed $validFrom = null,
        mixed $validUntil = null,
        bool $approved = true,
    ): AutomationKnowledgeSource {
        return AutomationKnowledgeSource::create([
            'title' => $title,
            'slug' => str($title)->slug().'-'.str()->random(5),
            'category' => 'Test standard',
            'source_type' => 'manual_standard',
            'owner_user_id' => $owner->id,
            'rbac_group_id' => $group?->id,
            'valid_from' => $validFrom,
            'valid_until' => $validUntil,
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => ['guidance', 'lifecycle'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => $approved,
            'created_by' => $owner->id,
            'approved_by' => $approved ? $owner->id : null,
            'approved_at' => $approved ? now() : null,
        ]);
    }
}
