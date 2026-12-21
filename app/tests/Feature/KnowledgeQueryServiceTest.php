<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeRetrievalEvent;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\KnowledgeGroundingService;
use App\Services\Knowledge\KnowledgeOntologyService;
use App\Services\Knowledge\KnowledgeQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class KnowledgeQueryServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_query_returns_focused_chunk_provenance_and_reconstructable_trace_without_raw_prompt(): void
    {
        $admin = $this->administrator();
        $source = $this->source(
            $admin,
            'Azure Linux ingress standard',
            "# Network exposure\n\nPublic SSH ingress is forbidden for Azure Linux workloads.\n\n## Evidence\n\nRetain the approved plan checksum and health verification.",
        );
        $prompt = 'block public ssh ingress';

        $result = app(KnowledgeQueryService::class)->query($prompt, 'azure', 'linux', $admin);

        $this->assertSame('completed', $result->status);
        $this->assertSame('2.0.0-phase2', $result->retrieverVersion);
        $this->assertNotEmpty($result->evidence);
        $evidence = $result->evidence[0];
        $this->assertSame($source->id, $evidence['source_id']);
        $this->assertSame($source->current_revision_id, $evidence['source_revision_id']);
        $this->assertSame(['Network exposure'], $evidence['heading_path']);
        $this->assertSame(hash('sha256', $evidence['content']), $evidence['excerpt_checksum']);
        $this->assertSame($source->checksum, $evidence['source_checksum']);
        $this->assertNotSame(hash('sha256', $prompt), $result->queryHash);
        $this->assertSame(
            hash('sha256', json_encode($result->context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            $result->contextChecksum,
        );

        $event = KnowledgeRetrievalEvent::findOrFail($result->eventId);
        $this->assertSame('completed', $event->status);
        $this->assertSame(count($result->evidence), $event->candidate_count);
        $this->assertSame(count($result->evidence), $event->selected_count);
        $this->assertSame($evidence['chunk_id'], $event->selected_chunks[0]['chunk_id']);
        $this->assertStringNotContainsString($prompt, json_encode($event->getAttributes(), JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('content', $event->candidate_trace[0]);
        $this->assertArrayNotHasKey('matched_terms', $event->candidate_trace[0]);
    }

    public function test_approved_ontology_aliases_expand_lexical_retrieval(): void
    {
        $admin = $this->administrator();
        $source = $this->source(
            $admin,
            'Remote access policy',
            'SSH ingress must use private connectivity and a separate approval.',
        );
        $ontology = app(KnowledgeOntologyService::class);
        $concept = $ontology->proposeConcept([
            'concept_type' => 'policy',
            'key' => 'policy:ssh-ingress',
            'label' => 'SSH ingress',
            'description' => 'Controlled remote access exposure.',
            'aliases' => ['remote administration exposure'],
            'origin' => 'knowledge',
            'source_revision_id' => $source->current_revision_id,
        ], $admin);
        $ontology->approveConcept($concept, $admin);

        $result = app(KnowledgeQueryService::class)->query(
            'harden remote administration exposure',
            'azure',
            'linux',
            $admin,
        );

        $this->assertSame('completed', $result->status);
        $this->assertSame($source->id, $result->evidence[0]['source_id']);
        $this->assertContains('policy:ssh-ingress', $result->evidence[0]['retrieval']['matched_concepts']);
        $this->assertStringContainsString('ontology alias expansion', $result->evidence[0]['retrieval']['reason']);
    }

    public function test_alias_expansion_respects_source_provider_and_os_scope(): void
    {
        $admin = $this->administrator();
        $ontology = app(KnowledgeOntologyService::class);
        foreach ([
            ['cobaltprotocol', 'azure', 'linux'],
            ['garnetprotocol', 'aws', 'linux'],
            ['violetprotocol', 'azure', 'windows'],
            ['bronzeprotocol', null, null],
        ] as [$term, $provider, $os]) {
            $source = $this->fixtureSource($admin, [
                'slug' => $term,
                'title' => $term,
                'category' => 'Security policy',
                'provider' => $provider,
                'os_family' => $os,
                'tags' => [],
                'content' => $term === 'cobaltprotocol' ? 'cobaltprotocol garnetprotocol' : $term,
                'is_approved' => true,
                'approved_at' => now()->subSecond(),
            ]);
            $concept = $ontology->proposeConcept([
                'concept_type' => 'policy',
                'key' => 'policy:'.$term,
                'label' => $term,
                'aliases' => $term === 'garnetprotocol'
                    ? ['shared obscure phrase', 'isolated shorthand']
                    : ['shared obscure phrase'],
                'origin' => 'knowledge',
                'source_revision_id' => $source->current_revision_id,
            ], $admin);
            $ontology->approveConcept($concept, $admin);
        }
        $catalogueConcept = $ontology->proposeConcept([
            'concept_type' => 'policy',
            'key' => 'policy:silvertoken',
            'label' => 'silvertoken',
            'aliases' => ['shared obscure phrase'],
            'origin' => 'catalogue',
            'origin_version' => 'test-1',
        ], $admin);
        $ontology->approveConcept($catalogueConcept, $admin);

        foreach ([
            ['azure', 'linux', ['policy:cobaltprotocol', 'policy:bronzeprotocol', 'policy:silvertoken']],
            ['aws', 'linux', ['policy:garnetprotocol', 'policy:bronzeprotocol', 'policy:silvertoken']],
            ['azure', 'windows', ['policy:violetprotocol', 'policy:bronzeprotocol', 'policy:silvertoken']],
            ['azure', null, ['policy:cobaltprotocol', 'policy:violetprotocol', 'policy:bronzeprotocol', 'policy:silvertoken']],
            [null, 'linux', ['policy:cobaltprotocol', 'policy:garnetprotocol', 'policy:bronzeprotocol', 'policy:silvertoken']],
            [null, null, ['policy:cobaltprotocol', 'policy:garnetprotocol', 'policy:violetprotocol', 'policy:bronzeprotocol', 'policy:silvertoken']],
        ] as [$provider, $os, $expected]) {
            $result = app(KnowledgeQueryService::class)->query('shared obscure phrase', $provider, $os, $admin);
            $this->assertSame('completed', $result->status);
            foreach ($result->evidence as $item) {
                $this->assertEqualsCanonicalizing($expected, $item['retrieval']['matched_concepts']);
            }
            foreach (KnowledgeRetrievalEvent::findOrFail($result->eventId)->candidate_trace as $candidate) {
                $this->assertEqualsCanonicalizing($expected, $candidate['matched_concepts']);
            }
        }

        $result = app(KnowledgeQueryService::class)->query('isolated shorthand', 'azure', 'linux', $admin);
        $this->assertSame('no_results', $result->status);
        $this->assertSame([], $result->evidence);
    }

    public function test_superseded_revision_chunks_cannot_match_after_the_new_revision_is_approved(): void
    {
        $admin = $this->administrator();
        $source = $this->source(
            $admin,
            'Network access controls',
            'Legacy rule: expose the administration port without private connectivity.',
        );
        $oldRevisionId = $source->current_revision_id;
        $replacement = 'Current rule: require private network boundaries for administrator access.';

        $source->update([
            'content' => $replacement,
            'checksum' => hash('sha256', $replacement),
            'approved_by' => $admin->id,
            'approved_at' => now()->subSecond(),
        ]);
        $source->refresh();

        $legacyResult = app(KnowledgeQueryService::class)->query(
            'administration port exposure',
            'azure',
            'linux',
            $admin,
        );
        $currentResult = app(KnowledgeQueryService::class)->query(
            'private network boundaries',
            'azure',
            'linux',
            $admin,
        );

        $this->assertSame('completed', $currentResult->status);
        $this->assertNotContains($oldRevisionId, array_column($legacyResult->evidence, 'source_revision_id'));
        $this->assertSame([$source->current_revision_id], array_column($currentResult->evidence, 'source_revision_id'));
        $this->assertNotContains($oldRevisionId, array_column($currentResult->evidence, 'source_revision_id'));
    }

    public function test_grounding_feature_flag_rolls_back_to_legacy_and_can_be_reenabled(): void
    {
        $admin = $this->administrator();
        $source = $this->source($admin, 'Scoped verification standard', 'Use approved verification evidence for changes.');
        $grounding = app(KnowledgeGroundingService::class);
        config()->set('knowledge-retrieval.query_service_enabled', false);

        $legacy = $grounding->ground('approved verification evidence', 'azure', 'linux', $admin);

        $this->assertSame('legacy_retriever', $legacy['mode']);
        $this->assertNull($legacy['query_result']);
        $this->assertSame([$source->id], array_column($legacy['sources'], 'id'));
        $this->assertDatabaseCount('knowledge_retrieval_events', 0);

        config()->set('knowledge-retrieval.query_service_enabled', true);
        $phase2 = $grounding->ground('approved verification evidence', 'azure', 'linux', $admin);

        $this->assertSame('knowledge_query_service', $phase2['mode']);
        $this->assertSame([$source->id], array_column($phase2['sources'], 'id'));
        $this->assertSame($source->current_revision_id, $phase2['sources'][0]['source_revision_id']);
        $this->assertDatabaseCount('knowledge_retrieval_events', 1);
    }

    public function test_no_result_and_denied_queries_fail_closed_and_are_audited(): void
    {
        $admin = $this->administrator();
        $this->source($admin, 'Known policy', 'Use approved private connectivity for administration.');

        $noResult = app(KnowledgeQueryService::class)->query('zxqv frobnicator 739', null, null, $admin);
        $this->assertSame('no_results', $noResult->status);
        $this->assertSame([], $noResult->evidence);
        $this->assertSame('no_results', KnowledgeRetrievalEvent::findOrFail($noResult->eventId)->status);

        $userWithoutPermission = User::factory()->create();
        $denied = app(KnowledgeQueryService::class)->query('private connectivity', null, null, $userWithoutPermission);
        $this->assertSame('denied', $denied->status);
        $this->assertSame([], $denied->context);
        $event = KnowledgeRetrievalEvent::findOrFail($denied->eventId);
        $this->assertSame('denied', $event->status);
        $this->assertSame(0, $event->candidate_count);
    }

    public function test_overlay_scope_is_applied_before_chunk_ranking(): void
    {
        $admin = $this->administrator();
        $role = Role::create([
            'name' => 'phase2_reader',
            'label' => 'Phase 2 reader',
            'description' => 'Reads scoped Automation Knowledge.',
            'permissions' => ['knowledge.read'],
            'is_system' => false,
        ]);
        $group = RbacGroup::create([
            'name' => 'Platform operations',
            'slug' => 'phase2-platform-operations',
            'description' => 'Platform-only guidance.',
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        $reader = User::factory()->create(['role_id' => $role->id]);
        $reader->rbacGroups()->attach($group);
        $otherReader = User::factory()->create(['role_id' => $role->id]);
        $global = $this->source($admin, 'Global verification policy', 'Retain verification evidence globally.');
        $overlay = $this->source($admin, 'Platform verification policy', 'Retain platform verification evidence.', $group);

        $authorised = app(KnowledgeQueryService::class)->query(
            'verification evidence', 'azure', 'linux', $reader, rbacGroupId: $group->id,
        );
        $this->assertEqualsCanonicalizing(
            [$global->id, $overlay->id],
            array_column($authorised->evidence, 'source_id'),
        );
        $this->assertSame([$group->id], $authorised->scope['overlay_group_ids']);

        $isolated = app(KnowledgeQueryService::class)->query(
            'verification evidence', 'azure', 'linux', $otherReader, rbacGroupId: $group->id,
        );
        $this->assertSame([$global->id], array_column($isolated->evidence, 'source_id'));
        $this->assertSame([], $isolated->scope['overlay_group_ids']);
    }

    public function test_context_budget_and_per_source_diversity_are_enforced(): void
    {
        config()->set('knowledge-retrieval.context_characters', 180);
        config()->set('knowledge-retrieval.characters_per_chunk', 100);
        config()->set('knowledge-retrieval.max_chunks_per_source', 1);
        $admin = $this->administrator();
        $repeated = str_repeat('approved verification evidence ', 60);
        $this->source($admin, 'First evidence standard', "# First\n\n{$repeated}\n\n# Second\n\n{$repeated}");
        $this->source($admin, 'Second evidence standard', $repeated);

        $result = app(KnowledgeQueryService::class)->query('approved verification evidence', null, null, $admin, 5);

        $this->assertLessThanOrEqual(180, array_sum(array_map(
            fn (array $item): int => mb_strlen($item['content']),
            $result->context,
        )));
        $sourceCounts = array_count_values(array_column($result->evidence, 'source_id'));
        $this->assertSame(1, max($sourceCounts));
    }

    public function test_phase_two_query_quality_meets_the_frozen_phase_zero_baseline_without_leakage(): void
    {
        $fixture = json_decode(
            file_get_contents(base_path('tests/Fixtures/automation-knowledge-retrieval-baseline.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $admin = $this->administrator();
        $sources = collect($fixture['sources'])->map(fn (array $source): AutomationKnowledgeSource => $this->fixtureSource($admin, $source));
        $sshSource = $sources->firstWhere('slug', 'azure-linux-ssh-policy');
        $ontology = app(KnowledgeOntologyService::class);
        $alias = $ontology->proposeConcept([
            'concept_type' => 'policy',
            'key' => 'policy:remote-admin-ssh',
            'label' => 'SSH ingress guidance',
            'description' => 'Approved SSH ingress control guidance.',
            'aliases' => ['remote administration exposure'],
            'origin' => 'knowledge',
            'source_revision_id' => $sshSource->current_revision_id,
        ], $admin);
        $ontology->approveConcept($alias, $admin);

        $precision = [];
        $recall = [];
        $reciprocalRanks = [];
        $prohibitedResults = 0;
        $service = app(KnowledgeQueryService::class);

        foreach ($fixture['cases'] as $case) {
            $result = $service->query(
                $case['query'],
                $case['provider'],
                $case['os_family'],
                $admin,
                $case['limit'],
            );
            $slugs = collect($result->evidence)
                ->map(fn (array $evidence): ?string => $sources->firstWhere('id', $evidence['source_id'])?->slug)
                ->filter()
                ->unique()
                ->values()
                ->all();
            $prohibitedResults += count(array_intersect($case['prohibited'], $slugs));

            $this->assertTrue($sources->every(
                fn (AutomationKnowledgeSource $source): bool => ! in_array($source->slug, $slugs, true)
                    || ($source->is_approved
                        && ($case['provider'] === null || $source->provider === null || $source->provider === $case['provider'])
                        && ($case['os_family'] === null || $source->os_family === null || $source->os_family === $case['os_family']))
            ), $case['id'].' returned unapproved or out-of-scope knowledge.');

            if ($case['relevant'] === []) {
                $this->assertSame('no_results', $result->status, $case['id'].' should return no evidence.');

                continue;
            }

            $relevantResults = array_values(array_intersect($slugs, $case['relevant']));
            $precision[] = count($relevantResults) / max(1, count($slugs));
            $recall[] = count($relevantResults) / count($case['relevant']);
            $firstRelevantRank = collect($slugs)->search(fn (string $slug): bool => in_array($slug, $case['relevant'], true));
            $reciprocalRanks[] = $firstRelevantRank === false ? 0 : 1 / ($firstRelevantRank + 1);
        }

        $actual = [
            'macro_precision_at_5' => round(array_sum($precision) / count($precision), 4),
            'macro_recall_at_5' => round(array_sum($recall) / count($recall), 4),
            'mean_reciprocal_rank' => round(array_sum($reciprocalRanks) / count($reciprocalRanks), 4),
            'prohibited_results' => $prohibitedResults,
        ];

        $this->assertGreaterThanOrEqual($fixture['baseline_metrics']['macro_precision_at_5'], $actual['macro_precision_at_5'], json_encode($actual, JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual($fixture['baseline_metrics']['macro_recall_at_5'], $actual['macro_recall_at_5'], json_encode($actual, JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual($fixture['baseline_metrics']['mean_reciprocal_rank'], $actual['mean_reciprocal_rank'], json_encode($actual, JSON_THROW_ON_ERROR));
        $this->assertSame(0, $actual['prohibited_results'], json_encode($actual, JSON_THROW_ON_ERROR));
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
    }

    private function source(
        User $owner,
        string $title,
        string $content,
        ?RbacGroup $group = null,
    ): AutomationKnowledgeSource {
        return AutomationKnowledgeSource::create([
            'title' => $title,
            'slug' => str($title)->slug().'-'.str()->random(6),
            'category' => 'Security policy',
            'source_type' => 'security_policy',
            'owner_user_id' => $owner->id,
            'rbac_group_id' => $group?->id,
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => ['approved', 'policy', 'verification'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $owner->id,
            'approved_by' => $owner->id,
            'approved_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function fixtureSource(User $owner, array $attributes): AutomationKnowledgeSource
    {
        $approved = (bool) $attributes['is_approved'];

        return AutomationKnowledgeSource::create([
            'title' => $attributes['title'],
            'slug' => $attributes['slug'],
            'category' => $attributes['category'],
            'source_type' => $approved ? 'security_policy' : 'manual_standard',
            'owner_user_id' => $owner->id,
            'provider' => $attributes['provider'],
            'os_family' => $attributes['os_family'],
            'tags' => $attributes['tags'],
            'content' => $attributes['content'],
            'checksum' => hash('sha256', $attributes['content']),
            'is_approved' => $approved,
            'created_by' => $owner->id,
            'approved_by' => $approved ? $owner->id : null,
            'approved_at' => $approved ? Carbon::parse($attributes['approved_at']) : null,
        ]);
    }
}
