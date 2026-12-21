<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeConcept;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\KnowledgeOntologyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KnowledgeOntologyGraphTest extends TestCase
{
    use RefreshDatabase;

    public function test_graph_page_and_data_require_knowledge_permissions(): void
    {
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->get(route('automation-knowledge.graph'))->assertForbidden();
        $this->actingAs($viewer)->get(route('automation-knowledge.graph-data'))->assertForbidden();
    }

    public function test_graph_page_renders_for_knowledge_managers(): void
    {
        $admin = $this->administrator();

        $this->actingAs($admin)
            ->get(route('automation-knowledge.graph'))
            ->assertOk()
            ->assertSee('Knowledge ontology graph')
            ->assertSee('id="ontologyGraph"', false);
    }

    public function test_graph_data_exposes_active_concepts_and_assertions_with_provenance(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);

        $control = $this->approvedConcept($admin, 'control', 'control:human-approval', 'Human approval');
        $risk = $this->approvedConcept($admin, 'risk', 'risk:public-exposure', 'Public exposure');
        $proposedConcept = $service->proposeConcept([
            'concept_type' => 'capability',
            'key' => 'capability:compute',
            'label' => 'Compute',
        ], $admin);

        $approved = $service->proposeAssertion([
            'subject_concept_id' => $control->id,
            'predicate' => 'MITIGATES',
            'object_concept_id' => $risk->id,
            'source_revision_id' => $this->citation($admin),
        ], $admin);
        $service->approveAssertion($approved, $admin);

        $response = $this->actingAs($admin)->get(route('automation-knowledge.graph-data'))->assertOk();

        $response->assertJsonPath('vocabulary_version', '1.0.0');
        $response->assertJsonFragment([
            'key' => 'control:human-approval',
            'state' => KnowledgeConcept::APPROVED,
            'scope' => 'Global',
            'degree' => 1,
        ]);
        $response->assertJsonFragment(['key' => 'capability:compute', 'state' => KnowledgeConcept::PROPOSED]);
        $response->assertJsonFragment([
            'source' => $control->id,
            'target' => $risk->id,
            'predicate' => 'MITIGATES',
            'state' => 'approved',
            'scope' => 'Global',
        ]);
        $this->assertSame($proposedConcept->fresh()->state, KnowledgeConcept::PROPOSED);
    }

    public function test_graph_data_excludes_withdrawn_assertions_and_deprecated_concepts(): void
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
        $service->approveAssertion($assertion, $admin);
        $service->withdrawAssertion($assertion->fresh(), $admin);

        $retired = $this->approvedConcept($admin, 'remediation', 'remediation:rotate-keys', 'Rotate keys');
        $service->deprecateConcept($retired, $admin);

        $response = $this->actingAs($admin)->get(route('automation-knowledge.graph-data'))->assertOk();

        $response->assertJsonCount(0, 'links');
        $response->assertJsonMissing(['key' => 'remediation:rotate-keys']);
        $response->assertJsonFragment(['key' => 'control:human-approval']);
    }

    private ?int $citationId = null;

    /** Published ontology records must cite an approved source revision. */
    private function citation(User $owner): int
    {
        $content = 'Human approval mitigates public exposure for governed capabilities.';

        return $this->citationId ??= AutomationKnowledgeSource::create([
            'title' => 'Ontology test standard',
            'slug' => 'ontology-test-standard-'.str()->random(5),
            'category' => 'Test standard',
            'source_type' => 'manual_standard',
            'owner_user_id' => $owner->id,
            'tags' => ['ontology'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $owner->id,
            'approved_by' => $owner->id,
            'approved_at' => now(),
        ])->current_revision_id;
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
}
