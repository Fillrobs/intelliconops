<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeConcept;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\KnowledgeOntologyLinter;
use App\Services\Knowledge\KnowledgeOntologyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KnowledgeOntologyLintTest extends TestCase
{
    use RefreshDatabase;

    public function test_lint_command_passes_for_a_consistent_graph(): void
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

        $report = app(KnowledgeOntologyLinter::class)->lint();

        $this->assertSame(['errors' => 0, 'warnings' => 0], $report['counts']);
        $this->assertSame(['concepts' => 2, 'assertions' => 1, 'edges' => 1], $report['inspected']);
        $this->artisan('automation-knowledge:lint-ontology')->assertSuccessful();
        $this->artisan('automation-knowledge:lint-ontology --json')->assertSuccessful();
    }

    public function test_linter_detects_projection_and_checksum_drift(): void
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

        DB::table('knowledge_assertions')->where('id', $assertion->id)->update(['checksum' => str_repeat('0', 64)]);
        DB::table('knowledge_edges')->where('knowledge_assertion_id', $assertion->id)->update(['predicate' => 'REQUIRES']);

        $report = app(KnowledgeOntologyLinter::class)->lint();
        $codes = collect($report['issues'])->pluck('code');

        $this->assertContains('assertion_checksum_mismatch', $codes);
        $this->assertContains('edge_projection_mismatch', $codes);
        $this->assertGreaterThanOrEqual(2, $report['counts']['errors']);
        $this->artisan('automation-knowledge:lint-ontology')->assertFailed();
    }

    public function test_linter_reports_published_records_without_source_or_catalogue_provenance(): void
    {
        $admin = $this->administrator();
        $concept = $this->approvedConcept($admin, 'risk', 'risk:public-exposure', 'Public exposure');
        DB::table('knowledge_concepts')->where('id', $concept->id)->update(['source_revision_id' => null]);

        $report = app(KnowledgeOntologyLinter::class)->lint();
        $issue = collect($report['issues'])->firstWhere('code', 'ontology_validation_failed');

        $this->assertSame('concept', $issue['record_type']);
        $this->assertStringContainsString('source_revision_id', $issue['message']);
        $this->artisan('automation-knowledge:lint-ontology')->assertFailed();
    }

    public function test_linter_detects_prohibited_cycles_contradictions_and_ambiguous_aliases(): void
    {
        $admin = $this->administrator();
        $service = app(KnowledgeOntologyService::class);
        $first = $this->approvedConcept($admin, 'capability', 'capability:first', 'First capability', ['shared capability']);
        $second = $this->approvedConcept($admin, 'capability', 'capability:second', 'Second capability', ['shared capability']);

        foreach ([[$first, $second], [$second, $first]] as [$subject, $object]) {
            $assertion = $service->proposeAssertion([
                'subject_concept_id' => $subject->id,
                'predicate' => 'DEPENDS_ON',
                'object_concept_id' => $object->id,
                'source_revision_id' => $this->citation($admin),
            ], $admin);
            $service->approveAssertion($assertion, $admin);
        }

        $policy = $this->approvedConcept($admin, 'policy', 'policy:restricted-capability', 'Restricted capability');
        foreach (['REQUIRES', 'FORBIDS'] as $predicate) {
            $assertion = $service->proposeAssertion([
                'subject_concept_id' => $policy->id,
                'predicate' => $predicate,
                'object_concept_id' => $first->id,
                'source_revision_id' => $this->citation($admin),
            ], $admin);
            $service->approveAssertion($assertion, $admin);
        }

        $report = app(KnowledgeOntologyLinter::class)->lint();
        $codes = collect($report['issues'])->pluck('code');

        $this->assertContains('prohibited_cycle', $codes);
        $this->assertContains('contradictory_assertions', $codes);
        $this->assertContains('ambiguous_concept_alias', $codes);
        $this->assertGreaterThanOrEqual(2, $report['counts']['errors']);
        $this->assertGreaterThanOrEqual(1, $report['counts']['warnings']);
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

    /** @param array<int, string> $aliases */
    private function approvedConcept(User $admin, string $type, string $key, string $label, array $aliases = []): KnowledgeConcept
    {
        $service = app(KnowledgeOntologyService::class);
        $concept = $service->proposeConcept([
            'concept_type' => $type,
            'key' => $key,
            'label' => $label,
            'source_revision_id' => $this->citation($admin),
            'aliases' => $aliases,
        ], $admin);

        return $service->approveConcept($concept, $admin);
    }
}
