<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeSourceRevision;
use App\Services\Knowledge\Embedding\EmbeddingEligibilityService;
use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingInputPreprocessor;
use App\Services\Knowledge\Embedding\EmbeddingProviderException;
use App\Services\Knowledge\Embedding\EmbeddingProviderInterface;
use App\Services\Knowledge\Embedding\EmbeddingVector;
use App\Services\Knowledge\Embedding\SemanticRetriever;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use App\Services\Knowledge\Embedding\Storage\InMemoryEmbeddingStorage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class Phase3OllamaIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('knowledge-embedding.rollout_scopes', 'global');
    }

    public function test_pinned_ollama_adapter_embeds_eligible_synthetic_document_and_query(): void
    {
        if (getenv('KNOWLEDGE_OLLAMA_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set KNOWLEDGE_OLLAMA_INTEGRATION=1 to test the isolated local model.');
        }

        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $eligibility = app(EmbeddingEligibilityService::class);
        $preprocessor = app(EmbeddingInputPreprocessor::class);
        $provider = app(EmbeddingProviderInterface::class);

        $revision = $this->syntheticRevision('Synthetic guidance: retain Ubuntu audit events for incident investigation.');
        $document = $preprocessor->prepare($eligibility->approvedDocumentInput($revision), $generation);
        $query = $preprocessor->prepare($eligibility->approvedQueryInput('How can Ubuntu activity be investigated?'), $generation);

        $this->assertEmbeddingMatches($provider->embedDocument($document), $generation, $document->checksum);
        $this->assertEmbeddingMatches($provider->embedQuery($query), $generation, $query->checksum);
    }

    public function test_pinned_ollama_adapter_rejects_an_oversized_document_without_truncating(): void
    {
        if (getenv('KNOWLEDGE_OLLAMA_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set KNOWLEDGE_OLLAMA_INTEGRATION=1 to test the isolated local model.');
        }

        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $revision = $this->syntheticRevision(str_repeat(' audit', 10000));
        $input = app(EmbeddingInputPreprocessor::class)->prepare(
            app(EmbeddingEligibilityService::class)->approvedDocumentInput($revision),
            $generation,
        );

        $this->expectException(EmbeddingProviderException::class);
        $this->expectExceptionMessage('Ollama returned an invalid embedding response.');

        app(EmbeddingProviderInterface::class)->embedDocument($input);
    }

    public function test_pinned_ollama_threshold_separates_synthetic_positive_and_negative_queries(): void
    {
        if (getenv('KNOWLEDGE_OLLAMA_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set KNOWLEDGE_OLLAMA_INTEGRATION=1 to test the isolated local model.');
        }

        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $eligibility = app(EmbeddingEligibilityService::class);
        $preprocessor = app(EmbeddingInputPreprocessor::class);
        $provider = app(EmbeddingProviderInterface::class);
        $revision = $this->syntheticRevision('Synthetic Ubuntu guidance: retain operating system audit logs for incident investigation.');
        $document = $provider->embedDocument($preprocessor->prepare(
            $eligibility->approvedDocumentInput($revision),
            $generation,
        ));
        $positive = $provider->embedQuery($preprocessor->prepare(
            $eligibility->approvedQueryInput('How can operating system activity be investigated?'),
            $generation,
        ));
        $negative = $provider->embedQuery($preprocessor->prepare(
            $eligibility->approvedQueryInput('What is the office lunch menu today?'),
            $generation,
        ));

        $positiveDistance = $this->cosineDistance($document->vector, $positive->vector);
        $negativeDistance = $this->cosineDistance($document->vector, $negative->vector);
        $this->assertLessThanOrEqual($generation['max_distance'], $positiveDistance);
        $this->assertGreaterThan($generation['max_distance'], $negativeDistance);
        $this->assertLessThan($negativeDistance, $positiveDistance);
    }

    public function test_pinned_ollama_runtime_reports_the_effective_context_and_embedding_dimensions(): void
    {
        if (getenv('KNOWLEDGE_OLLAMA_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set KNOWLEDGE_OLLAMA_INTEGRATION=1 to test the isolated local model.');
        }

        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        app(EmbeddingProviderInterface::class)->embedQuery(
            app(EmbeddingInputPreprocessor::class)->prepare(
                app(EmbeddingEligibilityService::class)->approvedQueryInput('Synthetic context verification query'),
                $generation,
            ),
        );
        $baseUrl = rtrim((string) config('knowledge-embedding.ollama.base_url'), '/');
        $show = Http::timeout(5)->post($baseUrl.'/api/show', ['model' => $generation['model']]);
        $running = Http::timeout(5)->get($baseUrl.'/api/ps');

        $this->assertTrue($show->successful());
        $modelInfo = $show->json('model_info');
        $this->assertIsArray($modelInfo);
        $this->assertSame(2048, $modelInfo['nomic-bert.context_length'] ?? null);
        $this->assertSame(768, $modelInfo['nomic-bert.embedding_length'] ?? null);
        $this->assertTrue($running->successful());
        $this->assertSame(2048, $running->json('models.0.context_length'));
        $this->assertSame(substr($generation['model_revision'], 7), $running->json('models.0.digest'));
    }

    public function test_unavailable_ollama_returns_a_safe_semantic_fallback(): void
    {
        if (getenv('KNOWLEDGE_OLLAMA_OUTAGE_TEST') !== '1') {
            $this->markTestSkipped('Set KNOWLEDGE_OLLAMA_OUTAGE_TEST=1 with the isolated service stopped.');
        }

        config([
            'knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42',
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);
        Log::spy();
        $result = app(SemanticRetriever::class)->retrieve('How can Ubuntu activity be investigated?', null, null, []);

        $this->assertSame('provider_unavailable', $result->fallbackReason);
        $this->assertSame([], $result->candidates);
        Log::shouldHaveReceived('warning')->once()->with('Semantic retrieval unavailable.', [
            'reason' => 'provider_unavailable',
            'generation_id' => 'nomic-embed-text-v1.5-0a109f42',
        ]);
    }

    public function test_ollama_request_timeout_returns_a_safe_semantic_fallback(): void
    {
        if (getenv('KNOWLEDGE_OLLAMA_TIMEOUT_TEST') !== '1') {
            $this->markTestSkipped('Set KNOWLEDGE_OLLAMA_TIMEOUT_TEST=1 with the isolated slow fixture service.');
        }

        config([
            'knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42',
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'knowledge-embedding.ollama.connect_timeout_seconds' => 1,
            'knowledge-embedding.ollama.timeout_seconds' => 1,
        ]);
        $this->app->instance(EmbeddingStorageInterface::class, new InMemoryEmbeddingStorage);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $tags = Http::timeout(2)->get(config('knowledge-embedding.ollama.base_url').'/api/tags');
        $this->assertTrue($tags->successful());
        $this->assertSame('ollama-timeout', $tags->header('X-Phase3-Test-Fixture'));
        $this->assertSame(substr($generation['model_revision'], 7), $tags->json('models.0.digest'));

        Log::spy();
        $start = hrtime(true);
        $result = app(SemanticRetriever::class)->retrieve('How can Ubuntu activity be investigated?', null, null, []);
        $elapsed = (hrtime(true) - $start) / 1_000_000_000;

        $this->assertGreaterThanOrEqual(0.5, $elapsed);
        $this->assertLessThan(5.0, $elapsed);
        $this->assertSame('provider_unavailable', $result->fallbackReason);
        $this->assertSame([], $result->candidates);
        Log::shouldHaveReceived('warning')->once()->with('Semantic retrieval unavailable.', [
            'reason' => 'provider_unavailable',
            'generation_id' => 'nomic-embed-text-v1.5-0a109f42',
        ]);
    }

    private function syntheticRevision(string $content): KnowledgeSourceRevision
    {
        $revision = new KnowledgeSourceRevision([
            'id' => 1,
            'state' => KnowledgeSourceRevision::APPROVED,
            'data_classification' => 'public',
            'content' => $content,
        ]);
        $source = new AutomationKnowledgeSource;
        $source->forceFill(['current_revision_id' => 1, 'is_approved' => true]);
        $revision->setRelation('source', $source);

        return $revision;
    }

    /** @param array<string, mixed> $generation */
    private function assertEmbeddingMatches(EmbeddingVector $embedding, array $generation, string $checksum): void
    {
        $this->assertSame('ollama', $embedding->provider);
        $this->assertSame($generation['model'], $embedding->model);
        $this->assertSame($generation['model_revision'], $embedding->modelRevision);
        $this->assertSame($checksum, $embedding->inputChecksum);
        $this->assertSame(768, $embedding->dimensions);
        $this->assertCount(768, $embedding->vector);
        $this->assertEqualsWithDelta(1.0, sqrt(array_sum(array_map(
            fn (float $value): float => $value * $value,
            $embedding->vector,
        ))), 0.000001);
    }

    /**
     * @param  array<int, float>  $left
     * @param  array<int, float>  $right
     */
    private function cosineDistance(array $left, array $right): float
    {
        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;
        foreach ($left as $index => $value) {
            $dot += $value * $right[$index];
            $leftNorm += $value ** 2;
            $rightNorm += $right[$index] ** 2;
        }

        return 1.0 - ($dot / (sqrt($leftNorm) * sqrt($rightNorm)));
    }
}
