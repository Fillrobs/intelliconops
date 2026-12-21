<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeAssertion;
use App\Models\KnowledgeConcept;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\KnowledgeOntologyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class KnowledgeOntologyTest extends TestCase
{
    use RefreshDatabase;

    public function test_approving_an_assertion_projects_an_edge_and_withdrawal_removes_it(): void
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

        $this->assertSame(KnowledgeAssertion::PROPOSED, $assertion->state);
        $this->assertSame('1.0.0', $assertion->ontology_version);
        $this->assertDatabaseCount('knowledge_edges', 0);

        $service->approveAssertion($assertion, $admin);
        $this->assertSame(KnowledgeAssertion::APPROVED, $assertion->fresh()->state);
        $this->assertDatabaseHas('knowledge_edges', [
            'knowledge_assertion_id' => $assertion->id,
            'subject_concept_id' => $control->id,
            'predicate' => 'MITIGATES',
            'object_concept_id' => $risk->id,
            'rbac_group_id' => null,
        ]);

        $service->withdrawAssertion($assertion->fresh(), $admin);
        $this->assertSame(KnowledgeAssertion::WITHDRAWN, $assertion->fresh()->state);
        $this->assertNotNull($assertion->fresh()->withdrawn_at);
        $this->assertDatabaseCount('knowledge_edges', 0);
    }

    public function test_uncontrolled_predicates_type_pairs_and_keys_are_rejected(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $policy = $this->approvedConcept($admin, 'policy', 'policy:no-public-ssh', 'No public SSH');
        $risk = $this->approvedConcept($admin, 'risk', 'risk:public-exposure', 'Public exposure');

        try {
            $service->proposeAssertion([
                'subject_concept_id' => $policy->id,
                'predicate' => 'RELATES_TO',
                'object_concept_id' => $risk->id,
                'source_revision_id' => $this->citation($admin),
            ], $admin);
            $this->fail('An uncontrolled predicate was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('predicate', $exception->errors());
        }

        try {
            $service->proposeAssertion([
                'subject_concept_id' => $policy->id,
                'predicate' => 'MITIGATES',
                'object_concept_id' => $risk->id,
                'source_revision_id' => $this->citation($admin),
            ], $admin);
            $this->fail('A policy was accepted as a MITIGATES source.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('subject_concept_id', $exception->errors());
        }

        try {
            $service->proposeConcept([
                'concept_type' => 'policy',
                'key' => 'capability:collect-vm-stats',
                'label' => 'Mismatched namespace',
            ], $admin);
            $this->fail('A concept key outside its type namespace was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('key', $exception->errors());
        }
    }

    public function test_provenance_and_scope_inheritance_are_enforced(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $group = RbacGroup::create([
            'name' => 'Platform',
            'slug' => 'platform',
            'description' => 'Platform knowledge scope.',
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
            'is_active' => true,
        ]);
        $overlaySource = $this->knowledgeSource($admin, $group);

        try {
            $service->proposeConcept([
                'concept_type' => 'standard',
                'key' => 'standard:ubuntu-patching',
                'label' => 'Ubuntu patching convention',
                'origin' => 'knowledge',
            ], $admin);
            $this->fail('A knowledge-derived concept without a source revision was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source_revision_id', $exception->errors());
        }

        try {
            $service->proposeConcept([
                'concept_type' => 'standard',
                'key' => 'standard:ubuntu-patching',
                'label' => 'Ubuntu patching convention',
                'origin' => 'knowledge',
                'source_revision_id' => $overlaySource->current_revision_id,
                'rbac_group_id' => null,
            ], $admin);
            $this->fail('An overlay-derived concept escaped into global scope.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rbac_group_id', $exception->errors());
        }

        try {
            $service->proposeConcept([
                'concept_type' => 'capability',
                'key' => 'capability:collect-vm-stats',
                'label' => 'Collect VM stats',
                'origin' => 'catalogue',
            ], $admin);
            $this->fail('A catalogue projection without a version was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('origin_version', $exception->errors());
        }

        $scoped = $service->proposeConcept([
            'concept_type' => 'standard',
            'key' => 'standard:ubuntu-patching',
            'label' => 'Ubuntu patching convention',
            'origin' => 'knowledge',
            'source_revision_id' => $overlaySource->current_revision_id,
            'rbac_group_id' => $group->id,
        ], $admin);
        $this->assertSame($group->id, $scoped->rbac_group_id);
    }

    public function test_overlay_concepts_cannot_be_connected_by_a_global_or_cross_overlay_assertion(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $group = RbacGroup::create([
            'name' => 'Platform',
            'slug' => 'platform-ontology',
            'description' => 'Platform knowledge scope.',
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
            'is_active' => true,
        ]);
        $overlaySource = $this->knowledgeSource($admin, $group);
        $control = $service->proposeConcept([
            'concept_type' => 'control',
            'key' => 'control:overlay-approval',
            'label' => 'Overlay approval',
            'origin' => 'knowledge',
            'source_revision_id' => $overlaySource->current_revision_id,
            'rbac_group_id' => $group->id,
        ], $admin);
        $service->approveConcept($control, $admin);
        $risk = $this->approvedConcept($admin, 'risk', 'risk:public-exposure', 'Public exposure');

        try {
            $service->proposeAssertion([
                'subject_concept_id' => $control->id,
                'predicate' => 'MITIGATES',
                'object_concept_id' => $risk->id,
                'source_revision_id' => $this->citation($admin),
            ], $admin);
            $this->fail('An overlay concept was connected through a global assertion.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rbac_group_id', $exception->errors());
        }

        $assertion = $service->proposeAssertion([
            'subject_concept_id' => $control->id,
            'predicate' => 'MITIGATES',
            'object_concept_id' => $risk->id,
            'rbac_group_id' => $group->id,
            'source_revision_id' => $overlaySource->current_revision_id,
        ], $admin);
        $service->approveAssertion($assertion, $admin);

        $this->assertDatabaseHas('knowledge_edges', [
            'knowledge_assertion_id' => $assertion->id,
            'rbac_group_id' => $group->id,
        ]);
    }

    public function test_knowledge_derived_records_require_a_current_approved_revision_at_publication(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $source = $this->knowledgeSource($admin, null);
        $source->currentRevision()->update([
            'state' => 'withdrawn',
            'withdrawn_at' => now(),
            'valid_until' => now(),
        ]);

        $concept = $service->proposeConcept([
            'concept_type' => 'standard',
            'key' => 'standard:withdrawn-source',
            'label' => 'Withdrawn source standard',
            'origin' => 'knowledge',
            'source_revision_id' => $source->current_revision_id,
        ], $admin);

        try {
            $service->approveConcept($concept, $admin);
            $this->fail('A concept derived from a withdrawn revision was published.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source_revision_id', $exception->errors());
        }

        $this->assertSame(KnowledgeConcept::PROPOSED, $concept->fresh()->state);
    }

    public function test_manual_records_cannot_be_published_without_a_source_citation(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $control = $this->approvedConcept($admin, 'control', 'control:human-approval', 'Human approval');
        $risk = $this->approvedConcept($admin, 'risk', 'risk:public-exposure', 'Public exposure');
        $uncitedConcept = $service->proposeConcept([
            'concept_type' => 'risk',
            'key' => 'risk:uncited',
            'label' => 'Uncited risk',
        ], $admin);
        $uncitedAssertion = $service->proposeAssertion([
            'subject_concept_id' => $control->id,
            'predicate' => 'MITIGATES',
            'object_concept_id' => $risk->id,
        ], $admin);

        foreach ([
            fn () => $service->approveConcept($uncitedConcept, $admin),
            fn () => $service->approveAssertion($uncitedAssertion, $admin),
        ] as $publish) {
            try {
                $publish();
                $this->fail('A record with no source or catalogue provenance was published.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('source_revision_id', $exception->errors());
            }
        }

        $this->assertSame(KnowledgeConcept::PROPOSED, $uncitedConcept->fresh()->state);
        $this->assertDatabaseCount('knowledge_edges', 0);
    }

    public function test_publication_requires_approved_concepts_and_rejects_duplicates(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $module = $this->approvedConcept($admin, 'iac_module', 'iac-module:azure/linux_vm@1.0.0', 'Azure Linux VM module');
        $capability = $service->proposeConcept([
            'concept_type' => 'capability',
            'key' => 'capability:provision-linux-vm',
            'label' => 'Provision Linux VM',
            'source_revision_id' => $this->citation($admin),
        ], $admin);

        $assertion = $service->proposeAssertion([
            'subject_concept_id' => $module->id,
            'predicate' => 'IMPLEMENTS',
            'object_concept_id' => $capability->id,
            'source_revision_id' => $this->citation($admin),
        ], $admin);

        try {
            $service->approveAssertion($assertion, $admin);
            $this->fail('An assertion with a proposed object concept was published.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('object_concept_id', $exception->errors());
        }

        try {
            $service->proposeAssertion([
                'subject_concept_id' => $module->id,
                'predicate' => 'IMPLEMENTS',
                'object_concept_id' => $capability->id,
                'source_revision_id' => $this->citation($admin),
            ], $admin);
            $this->fail('A duplicate active triple was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('predicate', $exception->errors());
        }

        $service->approveConcept($capability, $admin);
        $service->approveAssertion($assertion->fresh(), $admin);
        $this->assertDatabaseCount('knowledge_edges', 1);

        try {
            $service->deprecateConcept($capability->fresh(), $admin);
            $this->fail('A concept with approved assertions was deprecated.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('state', $exception->errors());
        }
    }

    public function test_assertion_publication_requires_an_active_validity_window(): void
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
            'valid_until' => now()->subMinute(),
        ], $admin);

        try {
            $service->approveAssertion($assertion, $admin);
            $this->fail('An assertion outside its validity window was published.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('valid_from', $exception->errors());
        }

        $this->assertSame(KnowledgeAssertion::PROPOSED, $assertion->fresh()->state);
        $this->assertDatabaseCount('knowledge_edges', 0);
    }

    public function test_ontology_management_requires_the_explicit_permission_and_records_are_immutable(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $viewer = User::factory()->create();

        try {
            $service->proposeConcept([
                'concept_type' => 'risk',
                'key' => 'risk:unreviewed-change',
                'label' => 'Unreviewed change',
            ], $viewer);
            $this->fail('A user without knowledge.ontology.manage proposed a concept.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('knowledge_concepts', 0);
        }

        $concept = $this->approvedConcept($admin, 'risk', 'risk:unreviewed-change', 'Unreviewed change');

        try {
            $concept->update(['key' => 'risk:renamed-identity']);
            $this->fail('A concept key was edited in place.');
        } catch (LogicException) {
            $this->assertSame('risk:unreviewed-change', $concept->fresh()->key);
        }

        $this->expectException(LogicException::class);
        $concept->fresh()->delete();
    }

    private ?int $citationId = null;

    /** Published ontology records must cite an approved source revision. */
    private function citation(User $owner): int
    {
        return $this->citationId ??= $this->knowledgeSource($owner, null)->current_revision_id;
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

    private function knowledgeSource(User $owner, ?RbacGroup $group): AutomationKnowledgeSource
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
