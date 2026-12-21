<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeRetrievalEvent;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\BlueprintDraftAssistant;
use App\Services\Knowledge\Embedding\ApprovedEmbeddingInput;
use App\Services\Knowledge\Embedding\EmbeddingEligibilityService;
use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingInputPreprocessor;
use App\Services\Knowledge\Embedding\EmbeddingProviderException;
use App\Services\Knowledge\Embedding\EmbeddingProviderInterface;
use App\Services\Knowledge\Embedding\EmbeddingVector;
use App\Services\Knowledge\Embedding\SemanticRetriever;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use App\Services\Knowledge\Embedding\Storage\InMemoryEmbeddingStorage;
use App\Services\Knowledge\KnowledgeGroundingService;
use App\Services\Knowledge\KnowledgeQueryService;
use App\Services\Knowledge\LocalSearchContextMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Phase3HybridRetrievalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->app->instance(EmbeddingStorageInterface::class, new InMemoryEmbeddingStorage);
        config()->set('knowledge-embedding.rollout_scopes', 'global');
    }

    protected function tearDown(): void
    {
        Cache::flush();

        parent::tearDown();
    }

    public function test_hybrid_query_fuses_lexical_and_semantic_candidates_with_complete_audit_metadata(): void
    {
        $admin = $this->administrator();
        $lexical = $this->source($admin, 'Quasar network standard', 'Quasar firewall routing must retain verification evidence.');
        $semantic = $this->source($admin, 'Unrelated maintenance standard', 'Use bounded maintenance windows and record operator approval.');
        $prompt = 'quasar firewall routing';
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);

        $registry = app(EmbeddingGenerationRegistry::class);
        $generation = $registry->active();
        $input = app(EmbeddingEligibilityService::class)->approvedQueryInput($prompt);
        $input = app(EmbeddingInputPreprocessor::class)->prepare($input, $generation);
        $embedding = app(EmbeddingProviderInterface::class)->embedQuery($input);
        app(EmbeddingStorageInterface::class)->store(
            $semantic->currentRevision->chunks()->firstOrFail(),
            $generation['id'],
            $generation,
            $embedding,
        );

        $result = app(KnowledgeQueryService::class)->query($prompt, 'azure', 'linux', $admin);
        $event = KnowledgeRetrievalEvent::findOrFail($result->eventId);

        $this->assertSame('hybrid', $result->requestedMode);
        $this->assertSame('hybrid', $result->effectiveMode);
        $this->assertNull($result->fallbackReason);
        $this->assertSame('3.0.0-phase3-hybrid', $result->retrieverVersion);
        $this->assertEqualsCanonicalizing([$lexical->id, $semantic->id], array_column($result->evidence, 'source_id'));
        $this->assertSame('fixture-v1', $event->embedding_generation_id);
        $this->assertSame('deterministic-token-hash', $event->retrieval_metadata['embedding_model']);
        $this->assertSame('fixture-v1', $event->retrieval_metadata['embedding_model_revision']);
        $this->assertSame('deterministic', $event->retrieval_metadata['embedding_provider']);
        $this->assertEquals(2.0, $event->retrieval_metadata['semantic_max_distance']);
        $this->assertSame(60, $event->retrieval_metadata['rrf_constant']);
        $this->assertSame('best_rank_then_chunk_id', $event->retrieval_metadata['fusion_tie_break']);
        $this->assertSame(1, $event->retrieval_metadata['lexical_candidate_count']);
        $this->assertSame(1, $event->retrieval_metadata['semantic_candidate_count']);
        $this->assertArrayHasKey('lexical_ms', $event->retrieval_metadata['component_timings_ms']);
        $this->assertArrayHasKey('semantic_ms', $event->retrieval_metadata['component_timings_ms']);
        $this->assertArrayHasKey('query_embedding_ms', $event->retrieval_metadata['component_timings_ms']);
        $this->assertArrayHasKey('vector_search_ms', $event->retrieval_metadata['component_timings_ms']);
        $this->assertArrayHasKey('fusion_ms', $event->retrieval_metadata['component_timings_ms']);
        $this->assertContains(1, array_column($event->candidate_trace, 'lexical_rank'));
        $this->assertContains(1, array_column($event->candidate_trace, 'semantic_rank'));
        $this->assertStringNotContainsString($prompt, json_encode($event->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function test_local_session_switch_overrides_the_configured_mode_for_blueprint_retrieval(): void
    {
        $admin = $this->administrator();
        $lexical = $this->source($admin, 'Quasar network standard', 'Quasar firewall routing must retain verification evidence.');
        $semantic = $this->source($admin, 'Unrelated maintenance standard', 'Use bounded maintenance windows and record operator approval.');
        $prompt = 'quasar firewall routing';
        $this->app['env'] = 'local';
        config([
            'app.env' => 'local',
            'knowledge-retrieval.query_service_enabled' => true,
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => false,
        ]);
        $this->app->instance(EmbeddingStorageInterface::class, new class extends InMemoryEmbeddingStorage
        {
            public function available(): bool
            {
                return true;
            }
        });

        $registry = app(EmbeddingGenerationRegistry::class);
        $generation = $registry->active();
        $input = app(EmbeddingEligibilityService::class)->approvedQueryInput($prompt);
        $input = app(EmbeddingInputPreprocessor::class)->prepare($input, $generation);
        $embedding = app(EmbeddingProviderInterface::class)->embedQuery($input);
        app(EmbeddingStorageInterface::class)->store(
            $semantic->currentRevision->chunks()->firstOrFail(),
            $generation['id'],
            $generation,
            $embedding,
        );

        $request = request();
        $request->setLaravelSession(app('session')->driver());
        $request->session()->put(LocalSearchContextMode::SESSION_KEY, 'lexical');
        $lexicalResult = app(KnowledgeQueryService::class)->query($prompt, 'azure', 'linux', $admin);
        $lexicalEvent = KnowledgeRetrievalEvent::findOrFail($lexicalResult->eventId);

        $this->assertSame('lexical', $lexicalResult->requestedMode);
        $this->assertSame('lexical', $lexicalResult->effectiveMode);
        $this->assertSame([$lexical->id], array_column($lexicalResult->evidence, 'source_id'));
        $this->assertNull($lexicalEvent->embedding_generation_id);

        $request->session()->put(LocalSearchContextMode::SESSION_KEY, 'hybrid');
        $hybridResult = app(KnowledgeQueryService::class)->query($prompt, 'azure', 'linux', $admin);
        $hybridEvent = KnowledgeRetrievalEvent::findOrFail($hybridResult->eventId);

        $this->assertSame('hybrid', $hybridResult->requestedMode);
        $this->assertSame('hybrid', $hybridResult->effectiveMode);
        $this->assertEqualsCanonicalizing([$lexical->id, $semantic->id], array_column($hybridResult->evidence, 'source_id'));
        $this->assertSame($generation['id'], $hybridEvent->embedding_generation_id);
    }

    public function test_semantic_failure_preserves_exact_phase_two_order_and_reports_lexical_fallback(): void
    {
        $admin = $this->administrator();
        $this->source($admin, 'Primary verification rule', 'Retain approved verification evidence for every change.');
        $this->source($admin, 'Secondary verification rule', 'Approved verification evidence must be independently checked.');
        $prompt = 'approved verification evidence';
        config([
            'knowledge-embedding.enabled' => false,
            'knowledge-embedding.hybrid_enabled' => false,
        ]);
        $baseline = app(KnowledgeQueryService::class)->query($prompt, 'azure', 'linux', $admin);
        $baselineIds = array_column($baseline->evidence, 'chunk_id');

        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);
        $this->app->instance(EmbeddingProviderInterface::class, $this->unavailableProvider());
        $fallback = app(KnowledgeQueryService::class)->query($prompt, 'azure', 'linux', $admin);
        $event = KnowledgeRetrievalEvent::findOrFail($fallback->eventId);

        $this->assertSame($baselineIds, array_column($fallback->evidence, 'chunk_id'));
        $this->assertSame('2.0.0-phase2', $fallback->retrieverVersion);
        $this->assertSame('hybrid', $fallback->requestedMode);
        $this->assertSame('lexical', $fallback->effectiveMode);
        $this->assertSame('provider_unavailable', $fallback->fallbackReason);
        $this->assertSame('lexical', $event->effective_mode);
        foreach ($event->candidate_trace as $candidate) {
            $this->assertNull($candidate['semantic_rank']);
            $this->assertNull($candidate['fusion_rank']);
        }
    }

    public function test_hybrid_rollout_without_a_matching_scope_uses_lexical_without_a_provider_call(): void
    {
        $admin = $this->administrator();
        $group = RbacGroup::create([
            'name' => 'Unselected rollout',
            'slug' => 'unselected-rollout-'.str()->random(6),
            'role_id' => $admin->role_id,
            'is_active' => true,
        ]);
        $source = $this->source($admin, 'Scoped verification standard', 'Retain approved verification evidence.', (int) $group->id);
        $prompt = 'approved verification evidence';
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'knowledge-embedding.rollout_scopes' => '',
        ]);
        $provider = $this->unavailableProvider();
        $this->app->instance(EmbeddingProviderInterface::class, $provider);

        $result = app(KnowledgeQueryService::class)->query(
            $prompt,
            'azure',
            'linux',
            $admin,
            rbacGroupId: (int) $group->id,
        );

        $this->assertSame('completed', $result->status);
        $this->assertSame('lexical', $result->effectiveMode);
        $this->assertSame('rollout_scope_not_enabled', $result->fallbackReason);
        $this->assertSame(0, $provider->calls);
        $this->assertSame([$source->id], array_column($result->evidence, 'source_id'));
    }

    public function test_invalid_rollout_scope_fails_closed_to_lexical_with_a_safe_diagnostic(): void
    {
        $admin = $this->administrator();
        $source = $this->source($admin, 'Scoped verification standard', 'Retain approved verification evidence.');
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'knowledge-embedding.rollout_scopes' => '12,invalid',
        ]);
        $provider = $this->unavailableProvider();
        $this->app->instance(EmbeddingProviderInterface::class, $provider);
        Log::shouldReceive('warning')->once()->with('Semantic retrieval unavailable.', [
            'reason' => 'rollout_scope_configuration_invalid',
            'generation_id' => null,
        ]);

        $result = app(KnowledgeQueryService::class)->query(
            'approved verification evidence',
            'azure',
            'linux',
            $admin,
        );

        $this->assertSame('lexical', $result->effectiveMode);
        $this->assertSame('rollout_scope_configuration_invalid', $result->fallbackReason);
        $this->assertSame(0, $provider->calls);
        $this->assertSame([$source->id], array_column($result->evidence, 'source_id'));
    }

    public function test_mandatory_policy_is_first_and_survives_semantic_failure_for_an_unrelated_prompt(): void
    {
        $admin = $this->administrator();
        $policy = $this->mandatoryPolicy($admin);
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);
        $this->app->instance(EmbeddingProviderInterface::class, $this->unavailableProvider());

        $result = app(KnowledgeQueryService::class)->query(
            'create a small web service',
            'azure',
            'linux',
            $admin,
            environment: 'production',
            resourceType: 'virtual_machine',
        );
        $event = KnowledgeRetrievalEvent::findOrFail($result->eventId);

        $this->assertSame('completed', $result->status);
        $this->assertSame($policy->id, $result->evidence[0]['source_id']);
        $this->assertSame('mandatory', $result->evidence[0]['retrieval']['selection_reason']);
        $this->assertSame('ubuntu_auditd_v1', $result->evidence[0]['retrieval']['validator_key']);
        $this->assertSame('lexical', $result->effectiveMode);
        $this->assertSame('provider_unavailable', $result->fallbackReason);
        $this->assertTrue($event->candidate_trace[0]['selected']);
        $this->assertSame('mandatory', $event->candidate_trace[0]['selection_reason']);
        $this->assertNull($event->candidate_trace[0]['lexical_rank']);
    }

    public function test_unknown_mandatory_applicability_is_audited_and_blocks_grounded_generation(): void
    {
        $admin = $this->administrator();
        $this->mandatoryPolicy($admin);
        $result = app(KnowledgeQueryService::class)->query(
            'create a small web service',
            'azure',
            'linux',
            $admin,
            resourceType: 'virtual_machine',
        );

        $this->assertSame('policy_blocked', $result->status);
        $this->assertSame('blocked', $result->effectiveMode);
        $this->assertSame('unknown_environment', $result->scope['policy_blockers'][0]['reason']);
        $this->assertSame('policy_blocked', KnowledgeRetrievalEvent::findOrFail($result->eventId)->status);

        config()->set('knowledge-retrieval.query_service_enabled', true);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('unknown_environment');
        app(KnowledgeGroundingService::class)->ground(
            'create a small web service',
            'azure',
            'linux',
            $admin,
            resourceType: 'virtual_machine',
        );
    }

    public function test_blueprint_grounding_passes_the_explicit_environment_to_mandatory_selection(): void
    {
        $admin = $this->administrator();
        $policy = $this->mandatoryPolicy($admin);
        config()->set('knowledge-retrieval.query_service_enabled', true);

        $draft = app(BlueprintDraftAssistant::class)->generate(
            'Build an Azure Linux web service with deterministic health verification.',
            'azure',
            'linux',
            $admin,
            environment: 'production',
        );
        $event = KnowledgeRetrievalEvent::findOrFail($draft['retrieval_event_id']);

        $this->assertSame('production', $event->resolved_scope['environment']);
        $this->assertSame('virtual_machine', $event->resolved_scope['resource_type']);
        $this->assertSame($policy->current_revision_id, $event->selected_chunks[0]['source_revision_id']);
        $this->assertSame('mandatory', $event->selected_chunks[0]['selection_reason']);
    }

    public function test_mandatory_context_that_cannot_fit_is_blocked_instead_of_truncated(): void
    {
        $admin = $this->administrator();
        $this->mandatoryPolicy($admin, str_repeat('Mandatory audit evidence. ', 10));
        config([
            'knowledge-retrieval.characters_per_chunk' => 40,
            'knowledge-retrieval.context_characters' => 80,
        ]);

        $result = app(KnowledgeQueryService::class)->query(
            'audit configuration',
            'azure',
            'linux',
            $admin,
            environment: 'production',
            resourceType: 'virtual_machine',
        );

        $this->assertSame('policy_blocked', $result->status);
        $this->assertSame([], $result->context);
        $this->assertSame('mandatory_context_exceeds_budget', $result->fallbackReason);
    }

    public function test_provider_circuit_opens_after_bounded_failures(): void
    {
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'knowledge-embedding.circuit.failure_threshold' => 3,
            'knowledge-embedding.circuit.cooldown_seconds' => 30,
        ]);
        $provider = $this->unavailableProvider();
        $this->app->instance(EmbeddingProviderInterface::class, $provider);
        $retriever = app(SemanticRetriever::class);

        $reasons = [];
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $reasons[] = $retriever->retrieve('eligible circuit breaker query', null, null, [])->fallbackReason;
        }

        $this->assertSame(['provider_unavailable', 'provider_unavailable', 'provider_unavailable', 'provider_circuit_open'], $reasons);
        $this->assertSame(3, $provider->calls);
    }

    public function test_unexpected_provider_exception_is_contained_as_lexical_fallback(): void
    {
        $admin = $this->administrator();
        $source = $this->source($admin, 'Contain provider faults', 'Retain approved verification evidence after provider faults.');
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);
        $this->app->instance(EmbeddingProviderInterface::class, new class implements EmbeddingProviderInterface
        {
            public function embedDocument(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                throw new \RuntimeException('Synthetic unexpected failure with upstream detail.');
            }

            public function embedQuery(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                throw new \RuntimeException('Synthetic unexpected failure with upstream detail.');
            }

            public function name(): string
            {
                return 'unexpected-test-provider';
            }
        });

        $result = app(KnowledgeQueryService::class)->query(
            'approved verification evidence provider faults',
            'azure',
            'linux',
            $admin,
        );
        $event = KnowledgeRetrievalEvent::findOrFail($result->eventId);

        $this->assertSame([$source->id], array_column($result->evidence, 'source_id'));
        $this->assertSame('lexical', $result->effectiveMode);
        $this->assertSame('provider_error', $result->fallbackReason);
        $this->assertStringNotContainsString('upstream detail', json_encode($event->getAttributes(), JSON_THROW_ON_ERROR));
    }

    private function unavailableProvider(): EmbeddingProviderInterface
    {
        return new class implements EmbeddingProviderInterface
        {
            public int $calls = 0;

            public function embedDocument(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                throw new EmbeddingProviderException('Synthetic provider failure.');
            }

            public function embedQuery(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                $this->calls++;
                throw new EmbeddingProviderException('Synthetic provider failure.');
            }

            public function name(): string
            {
                return 'unavailable-test-provider';
            }
        };
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
    }

    private function source(User $owner, string $title, string $content, ?int $rbacGroupId = null): AutomationKnowledgeSource
    {
        return AutomationKnowledgeSource::create([
            'title' => $title,
            'slug' => str($title)->slug().'-'.str()->random(6),
            'category' => 'Operational standard',
            'source_type' => 'manual_standard',
            'rbac_group_id' => $rbacGroupId,
            'owner_user_id' => $owner->id,
            'provider' => 'azure',
            'os_family' => 'linux',
            'data_classification' => 'approved_internal',
            'policy_authority' => 'advisory',
            'tags' => ['phase3'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $owner->id,
            'approved_by' => $owner->id,
            'approved_at' => now(),
        ]);
    }

    private function mandatoryPolicy(User $owner, ?string $content = null): AutomationKnowledgeSource
    {
        $content ??= 'Ubuntu systems must install and enable auditd, persist sudoers rules, and verify loaded audit rules.';

        return AutomationKnowledgeSource::create([
            'title' => 'Mandatory Ubuntu auditd policy',
            'slug' => 'mandatory-ubuntu-auditd-'.str()->random(6),
            'category' => 'Security policy',
            'source_type' => 'security_policy',
            'owner_user_id' => $owner->id,
            'provider' => null,
            'os_family' => 'linux',
            'environment' => 'production',
            'resource_type' => 'virtual_machine',
            'data_classification' => 'approved_internal',
            'policy_authority' => 'mandatory',
            'validator_key' => 'ubuntu_auditd_v1',
            'tags' => ['ubuntu', 'auditd'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $owner->id,
            'approved_by' => $owner->id,
            'approved_at' => now(),
        ]);
    }
}
