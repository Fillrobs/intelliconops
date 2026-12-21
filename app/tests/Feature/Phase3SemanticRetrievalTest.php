<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeChunk;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\Embedding\EmbeddingEligibilityService;
use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingInputPreprocessor;
use App\Services\Knowledge\Embedding\EmbeddingProviderInterface;
use App\Services\Knowledge\Embedding\SemanticRetriever;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use App\Services\Knowledge\Embedding\Storage\InMemoryEmbeddingStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class Phase3SemanticRetrievalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(EmbeddingStorageInterface::class, new InMemoryEmbeddingStorage);
        config()->set('knowledge-embedding.rollout_scopes', 'global');
    }

    public function test_semantic_retrieval_filters_classification_applicability_and_scope_before_limit(): void
    {
        $admin = User::factory()->create(['role_id' => Role::where('name', 'administrator')->firstOrFail()->id]);
        $eligible = $this->createSource($admin->id, 'Eligible Linux guidance', 'public', 'aws', 'ubuntu');
        $confidential = $this->createSource($admin->id, 'Confidential Linux guidance', 'confidential', 'aws', 'ubuntu');
        $otherProvider = $this->createSource($admin->id, 'Azure Linux guidance', 'public', 'azure', 'ubuntu');
        $otherOs = $this->createSource($admin->id, 'Windows guidance', 'public', 'aws', 'windows');
        $group = RbacGroup::create([
            'name' => 'Semantic test overlay',
            'slug' => 'semantic-test-overlay-'.str()->random(6),
            'role_id' => $admin->role_id,
            'is_active' => true,
        ]);
        $overlay = $this->createSource($admin->id, 'Overlay Linux guidance', 'public', 'aws', 'ubuntu', (int) $group->id);
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'knowledge-embedding.rollout_scopes' => 'global,'.$group->id,
        ]);

        $eligibility = app(EmbeddingEligibilityService::class);
        $registry = app(EmbeddingGenerationRegistry::class);
        $generation = $registry->active();
        $eligibleChunk = $eligible->currentRevision->chunks()->firstOrFail();
        $documentInput = $eligibility->approvedDocumentInput($eligible->currentRevision, $eligibleChunk->content);
        $documentInput = app(EmbeddingInputPreprocessor::class)->prepare($documentInput, $generation);
        $embedding = app(EmbeddingProviderInterface::class)->embedDocument($documentInput);
        $storage = app(EmbeddingStorageInterface::class);
        $storage->store($eligibleChunk, $generation['id'], $generation, $embedding);

        foreach ([$confidential, $otherProvider, $otherOs, $overlay] as $source) {
            $chunk = $source->currentRevision->chunks()->firstOrFail();
            $storage->store($chunk, $generation['id'], $generation, $embedding);
        }

        $result = app(SemanticRetriever::class)->retrieve('Ubuntu audit logging guidance', 'aws', 'ubuntu', [], 10);

        $this->assertNull($result->fallbackReason);
        $this->assertSame(
            [$eligibleChunk->id],
            array_map(fn (array $candidate): int => (int) $candidate['chunk']->id, $result->candidates),
        );

        $overlayResult = app(SemanticRetriever::class)->retrieve('Ubuntu audit logging guidance', 'aws', 'ubuntu', [(int) $group->id], 10);
        $visibleIds = array_map(fn (array $candidate): int => (int) $candidate['chunk']->id, $overlayResult->candidates);
        sort($visibleIds);
        $expectedIds = [(int) $eligibleChunk->id, (int) $overlay->currentRevision->chunks()->firstOrFail()->id];
        sort($expectedIds);
        $this->assertSame($expectedIds, $visibleIds);
    }

    public function test_semantic_retrieval_is_inactive_until_both_embedding_flags_are_enabled(): void
    {
        config([
            'knowledge-embedding.enabled' => false,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);

        $result = app(SemanticRetriever::class)->retrieve('Ubuntu audit logging', null, null, []);

        $this->assertSame('embedding_disabled', $result->fallbackReason);
        $this->assertSame([], $result->candidates);
    }

    public function test_preprocessed_query_that_exceeds_the_limit_falls_back_without_sending_or_logging_it(): void
    {
        config([
            'knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42',
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);
        Http::fake();
        Log::spy();

        $result = app(SemanticRetriever::class)->retrieve(str_repeat('a', 4000), null, null, []);

        $this->assertSame('invalid_embedding_input', $result->fallbackReason);
        $this->assertSame([], $result->candidates);
        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->once()->with('Semantic retrieval unavailable.', [
            'reason' => 'invalid_embedding_input',
            'generation_id' => 'nomic-embed-text-v1.5-0a109f42',
        ]);
    }

    public function test_candidates_beyond_the_generation_threshold_return_an_explicit_no_match(): void
    {
        $admin = User::factory()->create(['role_id' => Role::where('name', 'administrator')->firstOrFail()->id]);
        $chunk = $this->createSource($admin->id, 'Distant semantic candidate', 'public', 'aws', 'ubuntu')
            ->currentRevision->chunks()->firstOrFail();
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'knowledge-embedding.generations.fixture-v1.max_distance' => 0.5,
        ]);
        $this->app->instance(EmbeddingStorageInterface::class, new class($chunk) extends InMemoryEmbeddingStorage
        {
            public function __construct(private readonly KnowledgeChunk $chunk) {}

            public function nearest(
                array $queryVector,
                array $generation,
                ?string $provider,
                ?string $osFamily,
                array $overlayGroupIds,
                int $limit,
            ): array {
                return [['chunk' => $this->chunk, 'distance' => 0.75]];
            }
        });

        $result = app(SemanticRetriever::class)->retrieve('Unrelated synthetic query', 'aws', 'ubuntu', []);

        $this->assertSame('below_relevance_threshold', $result->fallbackReason);
        $this->assertSame('fixture-v1', $result->generationId);
        $this->assertSame([], $result->candidates);
    }

    public function test_a_broken_log_sink_cannot_interrupt_semantic_fallback(): void
    {
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);
        $this->app->instance(EmbeddingStorageInterface::class, new class extends InMemoryEmbeddingStorage
        {
            public function available(): bool
            {
                return false;
            }
        });
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('log sink unavailable'));

        $result = app(SemanticRetriever::class)->retrieve('Synthetic eligible query', null, null, []);

        $this->assertSame('vector_storage_unavailable', $result->fallbackReason);
        $this->assertSame([], $result->candidates);
    }

    private function createSource(
        int $adminId,
        string $title,
        string $classification,
        string $provider,
        string $osFamily,
        ?int $rbacGroupId = null,
    ): AutomationKnowledgeSource {
        $content = $title.' content for isolated semantic retrieval testing.';

        return AutomationKnowledgeSource::create([
            'title' => $title,
            'slug' => str()->slug($title).'-'.str()->random(6),
            'category' => 'Test standard',
            'data_classification' => $classification,
            'policy_authority' => 'advisory',
            'provider' => $provider,
            'os_family' => $osFamily,
            'rbac_group_id' => $rbacGroupId,
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $adminId,
            'approved_by' => $adminId,
            'approved_at' => now(),
        ]);
    }
}
