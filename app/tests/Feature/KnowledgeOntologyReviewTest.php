<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeAssertion;
use App\Models\KnowledgeConcept;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\KnowledgeOntologyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KnowledgeOntologyReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_queue_requires_knowledge_access_and_renders_provenance(): void
    {
        $viewer = User::factory()->create();
        $admin = $this->administrator();
        $source = $this->knowledgeSource($admin);
        $service = app(KnowledgeOntologyService::class);

        $concept = $service->proposeConcept([
            'concept_type' => 'standard',
            'key' => 'standard:weekly-linux-patching',
            'label' => 'Weekly Linux patching',
            'description' => 'Patch Linux hosts through the approved maintenance workflow.',
            'aliases' => ['Linux patch cadence'],
            'origin' => 'knowledge',
            'source_revision_id' => $source->current_revision_id,
        ], $admin);

        $this->actingAs($viewer)
            ->get(route('automation-knowledge.review'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->get(route('automation-knowledge.review'))
            ->assertOk()
            ->assertSee('Ontology review queue')
            ->assertSee($concept->key)
            ->assertSee('Linux patch cadence')
            ->assertSee($source->title)
            ->assertSee('revision 1')
            ->assertSee('Global');
    }

    public function test_ontology_managers_can_propose_cited_concepts_and_relationships_for_review(): void
    {
        $admin = $this->administrator();
        $citation = $this->citation($admin);

        $this->actingAs($admin)
            ->from(route('automation-knowledge.review'))
            ->post(route('automation-knowledge.concepts.store'), [
                'concept_type' => 'policy',
                'key' => 'policy:weekly-patching',
                'label' => 'Weekly patching',
                'aliases' => 'Patch cadence, patch cadence, Weekly updates',
                'source_revision_id' => $citation,
            ])
            ->assertRedirect(route('automation-knowledge.review'))
            ->assertSessionHasNoErrors();

        $policy = KnowledgeConcept::where('key', 'policy:weekly-patching')->firstOrFail();
        $this->assertSame([KnowledgeConcept::PROPOSED, 'manual', $citation, null], [
            $policy->state, $policy->origin, $policy->source_revision_id, $policy->rbac_group_id,
        ]);
        $this->assertSame(['Patch cadence', 'Weekly updates'], $policy->aliases()->orderBy('alias')->pluck('alias')->all());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'knowledge_ontology.concept_proposed',
            'auditable_id' => (string) $policy->id,
            'user_id' => $admin->id,
        ]);

        $control = $this->approvedConcept($admin, 'control', 'control:human-approval', 'Human approval');
        $this->actingAs($admin)
            ->post(route('automation-knowledge.assertions.store'), [
                'subject_concept_id' => $policy->id,
                'predicate' => 'REQUIRES',
                'object_concept_id' => $control->id,
                'confidence' => '0.8',
                'source_revision_id' => $citation,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('knowledge_assertions', [
            'subject_concept_id' => $policy->id,
            'predicate' => 'REQUIRES',
            'object_concept_id' => $control->id,
            'state' => KnowledgeAssertion::PROPOSED,
            'source_revision_id' => $citation,
        ]);
        $this->assertDatabaseCount('knowledge_edges', 0);
        $this->actingAs($admin)
            ->get(route('automation-knowledge.review'))
            ->assertSee('policy:weekly-patching')
            ->assertSee('Approve both endpoint concepts before publishing this relationship.');
    }

    public function test_proposals_need_the_ontology_permission_a_citable_revision_and_inherit_overlay_scope(): void
    {
        $admin = $this->administrator();
        $approverRole = Role::create([
            'name' => 'knowledge_approver',
            'label' => 'Knowledge approver',
            'description' => 'Reviews sources without ontology ownership.',
            'permissions' => ['knowledge.approve'],
            'is_system' => false,
        ]);
        $managerRole = Role::create([
            'name' => 'ontology_manager',
            'label' => 'Ontology manager',
            'description' => 'Owns ontology proposals.',
            'permissions' => ['knowledge.ontology.manage'],
            'is_system' => false,
        ]);
        $group = RbacGroup::create([
            'name' => 'Platform',
            'slug' => 'platform-review',
            'description' => 'Platform knowledge scope.',
            'role_id' => $managerRole->id,
            'is_active' => true,
        ]);
        $member = User::factory()->create(['role_id' => $managerRole->id]);
        $member->rbacGroups()->attach($group);
        $outsider = User::factory()->create(['role_id' => $managerRole->id]);
        $overlay = $this->knowledgeSource($admin, $group);
        $withdrawn = $this->knowledgeSource($admin);
        $withdrawn->update(['is_approved' => false, 'approved_at' => null, 'approved_by' => null]);
        $payload = fn (int $revisionId, string $key) => [
            'concept_type' => 'standard',
            'key' => $key,
            'label' => 'Platform patching',
            'source_revision_id' => $revisionId,
        ];

        $this->actingAs(User::factory()->create(['role_id' => $approverRole->id]))
            ->post(route('automation-knowledge.concepts.store'), $payload($overlay->current_revision_id, 'standard:forbidden'))
            ->assertForbidden();
        $this->actingAs($outsider)
            ->post(route('automation-knowledge.concepts.store'), $payload($overlay->current_revision_id, 'standard:other-overlay'))
            ->assertSessionHasErrors('source_revision_id');
        $this->actingAs($member)
            ->post(route('automation-knowledge.concepts.store'), $payload($withdrawn->fresh()->current_revision_id, 'standard:withdrawn'))
            ->assertSessionHasErrors('source_revision_id');
        $this->assertDatabaseCount('knowledge_concepts', 0);

        $this->actingAs($member)
            ->post(route('automation-knowledge.concepts.store'), $payload($overlay->current_revision_id, 'standard:platform-patching'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('knowledge_concepts', [
            'key' => 'standard:platform-patching',
            'rbac_group_id' => $group->id,
            'source_revision_id' => $overlay->current_revision_id,
        ]);
    }

    public function test_concept_proposals_can_be_approved_or_declined_with_audit_history(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $approved = $service->proposeConcept([
            'concept_type' => 'risk',
            'key' => 'risk:configuration-drift',
            'label' => 'Configuration drift',
            'source_revision_id' => $this->citation($admin),
        ], $admin);
        $declined = $service->proposeConcept([
            'concept_type' => 'risk',
            'key' => 'risk:ambiguous-proposal',
            'label' => 'Ambiguous proposal',
        ], $admin);

        $this->actingAs($admin)
            ->from(route('automation-knowledge.review'))
            ->post(route('automation-knowledge.concepts.approve', $approved))
            ->assertRedirect(route('automation-knowledge.review'));

        $this->actingAs($admin)
            ->from(route('automation-knowledge.review'))
            ->post(route('automation-knowledge.concepts.reject', $declined))
            ->assertRedirect(route('automation-knowledge.review'));

        $this->assertSame(KnowledgeConcept::APPROVED, $approved->fresh()->state);
        $this->assertNotNull($approved->fresh()->approved_at);
        $this->assertSame($admin->id, $approved->fresh()->approved_by);
        $this->assertSame(KnowledgeConcept::DEPRECATED, $declined->fresh()->state);
        $this->assertNotNull($declined->fresh()->deprecated_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'knowledge_ontology.concept_approved',
            'auditable_id' => (string) $approved->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'knowledge_ontology.concept_declined',
            'auditable_id' => (string) $declined->id,
        ]);
    }

    public function test_relationship_approval_projects_an_edge_and_withdrawal_removes_it(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $control = $this->approvedConcept($admin, 'control', 'control:human-approval', 'Human approval');
        $risk = $this->approvedConcept($admin, 'risk', 'risk:public-exposure', 'Public exposure');
        $assertion = $service->proposeAssertion([
            'subject_concept_id' => $control->id,
            'predicate' => 'MITIGATES',
            'object_concept_id' => $risk->id,
            'source_revision_id' => $this->citation($admin),
        ], $admin);

        $this->actingAs($admin)
            ->from(route('automation-knowledge.review'))
            ->post(route('automation-knowledge.assertions.approve', $assertion))
            ->assertRedirect(route('automation-knowledge.review'));

        $this->assertSame(KnowledgeAssertion::APPROVED, $assertion->fresh()->state);
        $this->assertDatabaseHas('knowledge_edges', ['knowledge_assertion_id' => $assertion->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'knowledge_ontology.assertion_approved',
            'auditable_id' => (string) $assertion->id,
        ]);

        $this->actingAs($admin)
            ->from(route('automation-knowledge.review'))
            ->post(route('automation-knowledge.assertions.withdraw', $assertion))
            ->assertRedirect(route('automation-knowledge.review'));

        $this->assertSame(KnowledgeAssertion::WITHDRAWN, $assertion->fresh()->state);
        $this->assertNotNull($assertion->fresh()->withdrawn_at);
        $this->assertDatabaseMissing('knowledge_edges', ['knowledge_assertion_id' => $assertion->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'knowledge_ontology.assertion_withdrawn',
            'auditable_id' => (string) $assertion->id,
        ]);
    }

    public function test_declining_a_relationship_retains_history_without_projecting_an_edge(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $control = $this->approvedConcept($admin, 'control', 'control:human-approval', 'Human approval');
        $risk = $this->approvedConcept($admin, 'risk', 'risk:public-exposure', 'Public exposure');
        $assertion = $service->proposeAssertion([
            'subject_concept_id' => $control->id,
            'predicate' => 'MITIGATES',
            'object_concept_id' => $risk->id,
            'source_revision_id' => $this->citation($admin),
        ], $admin);

        $this->actingAs($admin)
            ->from(route('automation-knowledge.review'))
            ->post(route('automation-knowledge.assertions.reject', $assertion))
            ->assertRedirect(route('automation-knowledge.review'));

        $this->assertSame(KnowledgeAssertion::WITHDRAWN, $assertion->fresh()->state);
        $this->assertNotNull($assertion->fresh()->valid_until);
        $this->assertDatabaseCount('knowledge_edges', 0);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'knowledge_ontology.assertion_declined',
            'auditable_id' => (string) $assertion->id,
        ]);
    }

    public function test_relationship_approval_is_disabled_until_both_endpoints_are_approved(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $module = $this->approvedConcept($admin, 'iac_module', 'iac-module:azure/linux_vm@1.0.0', 'Azure Linux VM module');
        $capability = $service->proposeConcept([
            'concept_type' => 'capability',
            'key' => 'capability:provision-linux-vm',
            'label' => 'Provision Linux VM',
        ], $admin);
        $assertion = $service->proposeAssertion([
            'subject_concept_id' => $module->id,
            'predicate' => 'IMPLEMENTS',
            'object_concept_id' => $capability->id,
            'source_revision_id' => $this->citation($admin),
        ], $admin);

        $response = $this->actingAs($admin)->get(route('automation-knowledge.review'));

        $response->assertOk()
            ->assertSee('Approve both endpoint concepts before publishing this relationship.')
            ->assertSee('action="'.route('automation-knowledge.assertions.approve', $assertion).'"', false)
            ->assertSee('disabled', false);

        $this->actingAs($admin)
            ->post(route('automation-knowledge.assertions.approve', $assertion))
            ->assertSessionHasErrors('object_concept_id');
        $this->assertDatabaseCount('knowledge_edges', 0);
    }

    private ?int $citationId = null;

    /** Published ontology records must cite an approved source revision. */
    private function citation(User $owner): int
    {
        return $this->citationId ??= $this->knowledgeSource($owner)->current_revision_id;
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
    }

    private function approvedConcept(User $admin, string $type, string $key, string $label): KnowledgeConcept
    {
        $service = app(KnowledgeOntologyService::class);
        $concept = $service->proposeConcept([
            'concept_type' => $type,
            'key' => $key,
            'label' => $label,
            'source_revision_id' => $this->citation($admin),
        ], $admin);

        return $service->approveConcept($concept, $admin);
    }

    private function knowledgeSource(User $owner, ?RbacGroup $group = null): AutomationKnowledgeSource
    {
        $content = 'Ubuntu hosts patch weekly through the approved maintenance workflow.';

        return AutomationKnowledgeSource::create([
            'title' => 'Ubuntu patching convention',
            'slug' => 'ubuntu-patching-convention-'.str()->random(5),
            'category' => 'Patching standard',
            'source_type' => 'manual_standard',
            'owner_user_id' => $owner->id,
            'rbac_group_id' => $group?->id,
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => ['patching', 'ubuntu'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $owner->id,
            'approved_by' => $owner->id,
            'approved_at' => now(),
        ]);
    }
}
