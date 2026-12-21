<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeRetrievalEvent;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\KnowledgeOntologyService;
use App\Services\Knowledge\KnowledgeQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class KnowledgeQueryServicePhase2EvaluationTest extends TestCase
{
    use RefreshDatabase;

    public function test_phase_two_cases_retrieve_their_expected_sources_without_scope_leakage(): void
    {
        $phase0 = $this->loadFixture('automation-knowledge-retrieval-baseline.json');
        $phase2 = $this->loadFixture('automation-knowledge-retrieval-phase2.json');
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
        $sources = collect([...$phase0['sources'], ...$phase2['additional_sources']])
            ->map(fn (array $source): AutomationKnowledgeSource => $this->createSource($admin, $source))
            ->keyBy('slug');

        $sshSource = $sources->get('azure-linux-ssh-policy');
        $ontology = app(KnowledgeOntologyService::class);
        $alias = $ontology->proposeConcept([
            'concept_type' => 'policy',
            'key' => 'policy:phase2-remote-admin-ssh',
            'label' => 'SSH ingress guidance',
            'description' => 'Approved SSH ingress control guidance.',
            'aliases' => ['remote administration exposure'],
            'origin' => 'knowledge',
            'source_revision_id' => $sshSource->current_revision_id,
        ], $admin);
        $ontology->approveConcept($alias, $admin);

        $service = app(KnowledgeQueryService::class);
        foreach ($phase2['cases'] as $case) {
            $result = $service->query($case['query'], $case['provider'], $case['os_family'], $admin);
            $actualSlugs = collect($result->evidence)
                ->map(fn (array $evidence): string => $sources->first(
                    fn (AutomationKnowledgeSource $source): bool => (int) $source->id === (int) $evidence['source_id'],
                )->slug)
                ->unique()
                ->values()
                ->all();
            $candidateIds = array_column(KnowledgeRetrievalEvent::findOrFail($result->eventId)->candidate_trace, 'source_id');
            $candidates = $sources->filter(fn (AutomationKnowledgeSource $source): bool => in_array($source->id, $candidateIds, true));

            $this->assertSame('completed', $result->status, $case['id'].' returned no evidence.');
            $this->assertSame([], array_values(array_diff($case['expected'], $actualSlugs)), $case['id'].' missed expected sources.');
            $this->assertSame([], array_values(array_intersect($case['prohibited'], $actualSlugs)), $case['id'].' returned prohibited knowledge.');
            $this->assertCount(count(array_unique($candidateIds)), $candidates, $case['id'].' ranked an unknown source.');
            $this->assertSame([], array_values(array_intersect($case['prohibited'], $candidates->pluck('slug')->all())), $case['id'].' ranked prohibited knowledge.');
            $this->assertTrue($candidates->every(
                fn (AutomationKnowledgeSource $source): bool => $source->is_approved
                    && (($case['provider'] === null || $source->provider === null || $source->provider === $case['provider'])
                        && ($case['os_family'] === null || $source->os_family === null || $source->os_family === $case['os_family']))
            ), $case['id'].' returned knowledge outside provider or OS scope.');
        }
    }

    public function test_isolation_cases_exclude_ineligible_candidates_and_preserve_conflicting_approved_evidence(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06T12:00:00Z'));
        $fixture = $this->loadFixture('automation-knowledge-retrieval-phase2.json');
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
        $role = Role::create([
            'name' => 'phase2_evaluation_reader',
            'label' => 'Phase 2 evaluation reader',
            'description' => 'Reads scoped evaluation knowledge.',
            'permissions' => ['knowledge.read'],
            'is_system' => false,
        ]);
        $groups = collect(['team_a', 'team_b'])->mapWithKeys(fn (string $name): array => [
            $name => RbacGroup::create([
                'name' => $name,
                'slug' => str_replace('_', '-', $name),
                'role_id' => $role->id,
                'is_active' => true,
            ]),
        ]);
        $readers = ['admin' => $admin];
        foreach (['team_a', 'team_b'] as $name) {
            $readers[$name] = User::factory()->create(['role_id' => $role->id]);
            $readers[$name]->rbacGroups()->attach($groups[$name]);
        }

        $sources = collect($fixture['isolation_sources'])->mapWithKeys(function (array $source) use ($admin, $groups): array {
            $group = isset($source['group']) ? $groups[$source['group']] : null;
            $source['approved_at'] = now()->subMinutes(2);
            $model = $this->createSource($admin, $source, $group);

            return [$source['slug'] => $model];
        });
        $revised = $sources['revised-retention-policy'];
        $supersededRevisionId = $revised->current_revision_id;
        $replacement = collect($fixture['isolation_sources'])->firstWhere('slug', 'revised-retention-policy')['replacement_content'];
        $revised->update([
            'content' => $replacement,
            'checksum' => hash('sha256', $replacement),
            'approved_at' => now()->subMinute(),
        ]);
        $revised->refresh();

        $ontology = app(KnowledgeOntologyService::class);
        $alias = $ontology->proposeConcept([
            'concept_type' => 'policy',
            'key' => 'policy:coldglass-retention',
            'label' => 'coldglass retention',
            'aliases' => ['emergency coldglass'],
            'origin' => 'knowledge',
            'source_revision_id' => $sources['team-b-retention-policy']->current_revision_id,
            'rbac_group_id' => $groups['team_b']->id,
        ], $admin);
        $ontology->approveConcept($alias, $admin);

        foreach ($fixture['isolation_cases'] as $case) {
            if (isset($case['deactivate_group'])) {
                $groups[$case['deactivate_group']]->update(['is_active' => false]);
            }
            $reader = $readers[$case['reader']]->fresh();
            $groupId = $case['group'] === null ? null : $groups[$case['group']]->id;
            $result = app(KnowledgeQueryService::class)->query(
                $case['query'], 'azure', 'linux', $reader, rbacGroupId: $groupId,
            );
            $event = KnowledgeRetrievalEvent::findOrFail($result->eventId);
            $expectedIds = collect($case['expected'])->map(fn (string $slug): int => (int) $sources[$slug]->id)->all();

            $this->assertSame($expectedIds === [] ? 'no_results' : 'completed', $result->status, $case['id']);
            $this->assertEqualsCanonicalizing($expectedIds, array_column($result->evidence, 'source_id'), $case['id'].' selected unexpected sources.');
            $this->assertEqualsCanonicalizing($expectedIds, array_column($event->candidate_trace, 'source_id'), $case['id'].' ranked unexpected sources.');
            $this->assertSame($result->evidence, $result->context, $case['id'].' returned inconsistent context.');
            $this->assertNotContains($supersededRevisionId, array_column($event->candidate_trace, 'source_revision_id'), $case['id'].' ranked superseded evidence.');
            foreach ($event->candidate_trace as $candidate) {
                $this->assertSame($case['expected_concepts'] ?? [], $candidate['matched_concepts'], $case['id'].' exposed unexpected concepts.');
            }
            foreach ($result->evidence as $item) {
                $this->assertStringNotContainsString('180 days', $item['content'], $case['id'].' returned superseded content.');
                $this->assertSame(hash('sha256', $item['content']), $item['excerpt_checksum'], $case['id'].' returned an invalid citation.');
            }
            foreach ($case['expected_excerpts'] ?? [] as $slug => $excerpt) {
                $item = collect($result->evidence)->firstWhere('source_id', $sources[$slug]->id);
                $this->assertNotNull($item, $case['id'].' missed conflicting evidence.');
                $this->assertStringContainsString($excerpt, $item['content'], $case['id'].' returned the wrong revision.');
            }
        }
    }

    /** @return array<string, mixed> */
    private function loadFixture(string $name): array
    {
        return json_decode(
            file_get_contents(base_path("tests/Fixtures/{$name}")),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    /** @param array<string, mixed> $attributes */
    private function createSource(User $owner, array $attributes, ?RbacGroup $group = null): AutomationKnowledgeSource
    {
        $content = $attributes['content'];
        $approved = (bool) ($attributes['is_approved'] ?? true);

        return AutomationKnowledgeSource::create([
            'title' => $attributes['title'],
            'slug' => $attributes['slug'],
            'category' => $attributes['category'],
            'source_type' => $attributes['source_type'] ?? 'security_policy',
            'owner_user_id' => $owner->id,
            'rbac_group_id' => $group?->id,
            'valid_from' => $attributes['valid_from'] ?? null,
            'valid_until' => $attributes['valid_until'] ?? null,
            'provider' => $attributes['provider'],
            'os_family' => $attributes['os_family'],
            'tags' => $attributes['tags'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => $approved,
            'created_by' => $owner->id,
            'approved_by' => $approved ? $owner->id : null,
            'approved_at' => $approved ? Carbon::parse($attributes['approved_at'] ?? now()) : null,
        ]);
    }
}
