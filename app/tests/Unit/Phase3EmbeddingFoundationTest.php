<?php

namespace Tests\Unit;

use App\Services\Knowledge\Embedding\EmbeddingEligibilityService;
use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingInputPreprocessor;
use App\Services\Knowledge\Embedding\EmbeddingProviderException;
use App\Services\Knowledge\Embedding\EmbeddingProviderInterface;
use App\Services\Knowledge\Embedding\EmbeddingVector;
use App\Services\Knowledge\Embedding\OllamaEmbeddingProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class Phase3EmbeddingFoundationTest extends TestCase
{
    public function test_fixture_generation_has_versioned_provenance_and_produces_a_unit_vector(): void
    {
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $input = app(EmbeddingEligibilityService::class)->approvedQueryInput('Ubuntu audit logging');
        $vector = app(EmbeddingProviderInterface::class)->embedQuery($input);

        $this->assertSame('fixture-v1', $generation['id']);
        $this->assertSame('fixture-lowercase-token-v1', $generation['preprocessing_profile']);
        $this->assertSame('1.0.0', $generation['eligibility_policy_version']);
        $this->assertSame(2.0, $generation['max_distance']);
        $this->assertSame(768, $vector->dimensions);
        $this->assertCount(768, $vector->vector);
        $this->assertEqualsWithDelta(1.0, sqrt(array_sum(array_map(
            fn (float $value): float => $value * $value,
            $vector->vector,
        ))), 0.000001);
        $this->assertSame(hash('sha256', 'Ubuntu audit logging'), $vector->inputChecksum);
    }

    public function test_zero_norm_vectors_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-zero norm');

        new EmbeddingVector(
            vector: [0.0, 0.0],
            dimensions: 2,
            model: 'fixture',
            modelRevision: 'fixture-v1',
            inputChecksum: hash('sha256', ''),
            provider: 'deterministic',
        );
    }

    public function test_registry_rejects_distance_metrics_not_supported_by_storage(): void
    {
        config(['knowledge-embedding.generations.fixture-v1.distance' => 'euclidean']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('uses an unsupported distance metric');

        app(EmbeddingGenerationRegistry::class)->active();
    }

    public function test_registry_requires_a_bounded_generation_specific_relevance_threshold(): void
    {
        config(['knowledge-embedding.generations.fixture-v1.max_distance' => 2.01]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maximum cosine distance must be between 0 and 2');

        app(EmbeddingGenerationRegistry::class)->active();
    }

    public function test_query_eligibility_blocks_secret_material_and_invalid_classification(): void
    {
        $eligibility = app(EmbeddingEligibilityService::class);

        $this->assertTrue($eligibility->forQuery('How should Ubuntu audit events be retained?')->eligible);
        $this->assertSame(
            'sensitive_content_detected',
            $eligibility->forQuery('Use AWS_SECRET_ACCESS_KEY=abc123456789secretvalue')->reason,
        );
        $this->assertSame('classification_denied', $eligibility->forQuery('ordinary query', 'confidential')->reason);
    }

    public function test_ollama_provider_uses_pinned_digest_preprocessing_and_validates_response(): void
    {
        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $input = app(EmbeddingEligibilityService::class)->approvedQueryInput('Ubuntu audit logging');
        $prepared = app(EmbeddingInputPreprocessor::class)->prepare($input, $generation);
        $vector = array_fill(0, $generation['dimensions'], 0.0);
        $vector[0] = 3.0;
        $vector[1] = 4.0;

        Http::fake([
            'ollama.test/api/tags' => Http::sequence()
                ->push(['models' => [[
                    'name' => $generation['model'],
                    'digest' => substr($generation['model_revision'], 7),
                ]]])
                ->push(['models' => [[
                    'name' => $generation['model'],
                    'digest' => $generation['model_revision'],
                ]]]),
            'ollama.test/api/embed' => Http::response([
                'model' => $generation['model'],
                'embeddings' => [$vector],
            ]),
        ]);
        config(['knowledge-embedding.ollama.base_url' => 'http://ollama.test']);

        $embedding = app(OllamaEmbeddingProvider::class)->embedQuery($prepared);

        $this->assertSame($prepared->checksum, $embedding->inputChecksum);
        $this->assertSame(hash('sha256', 'search_query: Ubuntu audit logging'), $embedding->inputChecksum);
        $this->assertSame(0.6, $embedding->vector[0]);
        $this->assertSame(0.8, $embedding->vector[1]);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/embed')
            && $request['input'] === ['search_query: Ubuntu audit logging']
            && $request['truncate'] === false);
        Http::assertSentCount(3);
    }

    public function test_ollama_provider_rejects_an_installed_model_with_a_different_digest(): void
    {
        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        config(['knowledge-embedding.ollama.base_url' => 'http://ollama.test']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        Http::fake([
            'ollama.test/api/tags' => Http::response([
                'models' => [[
                    'name' => $generation['model'],
                    'digest' => str_repeat('0', 64),
                ]],
            ]),
        ]);

        try {
            app(OllamaEmbeddingProvider::class)->embedQuery(
                app(EmbeddingEligibilityService::class)->approvedQueryInput('Ubuntu audit logging'),
            );
            $this->fail('A mismatched installed model digest must be rejected.');
        } catch (EmbeddingProviderException $exception) {
            $this->assertSame('The installed Ollama model does not match the pinned generation.', $exception->getMessage());
        }

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/embed'));
    }

    public function test_ollama_provider_rejects_a_malformed_digest(): void
    {
        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        config(['knowledge-embedding.ollama.base_url' => 'http://ollama.test']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        Http::fake([
            'ollama.test/api/tags' => Http::response([
                'models' => [[
                    'name' => $generation['model'],
                    'digest' => 'invalid:'.substr($generation['model_revision'], 7),
                ]],
            ]),
        ]);

        try {
            app(OllamaEmbeddingProvider::class)->embedQuery(
                app(EmbeddingEligibilityService::class)->approvedQueryInput('Ubuntu audit logging'),
            );
            $this->fail('A malformed model digest must be rejected.');
        } catch (EmbeddingProviderException $exception) {
            $this->assertSame('The installed Ollama model does not match the pinned generation.', $exception->getMessage());
        }

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/embed'));
    }

    public function test_ollama_provider_rejects_model_changes_during_an_embedding_request(): void
    {
        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        config(['knowledge-embedding.ollama.base_url' => 'http://ollama.test']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $vector = array_fill(0, $generation['dimensions'], 0.0);
        $vector[0] = 1.0;
        $sequence = Http::sequence()
            ->push(['models' => [['name' => $generation['model'], 'digest' => substr($generation['model_revision'], 7)]]])
            ->push(['model' => $generation['model'], 'embeddings' => [$vector]])
            ->push(['models' => [['name' => $generation['model'], 'digest' => str_repeat('0', 64)]]]);
        Http::fake(['*' => $sequence]);

        try {
            app(OllamaEmbeddingProvider::class)->embedQuery(
                app(EmbeddingEligibilityService::class)->approvedQueryInput('Ubuntu audit logging'),
            );
            $this->fail('A model change during an embedding request must be rejected.');
        } catch (EmbeddingProviderException $exception) {
            $this->assertSame('The installed Ollama model does not match the pinned generation.', $exception->getMessage());
        }

        Http::assertSentCount(3);
    }

    public function test_ollama_provider_rejects_wrong_dimension_responses(): void
    {
        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        config(['knowledge-embedding.ollama.base_url' => 'http://ollama.test']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        Http::fake([
            'ollama.test/api/tags' => Http::response([
                'models' => [['name' => $generation['model'], 'digest' => substr($generation['model_revision'], 7)]],
            ]),
            'ollama.test/api/embed' => Http::response([
                'model' => $generation['model'],
                'embeddings' => [[1.0, 0.0]],
            ]),
        ]);

        try {
            app(OllamaEmbeddingProvider::class)->embedQuery(
                app(EmbeddingEligibilityService::class)->approvedQueryInput('Ubuntu audit logging'),
            );
            $this->fail('Wrong vector dimensions must be rejected.');
        } catch (EmbeddingProviderException $exception) {
            $this->assertSame('Ollama returned an invalid embedding response.', $exception->getMessage());
        }
    }

    public function test_ollama_provider_reports_a_gateway_outage_as_unavailable(): void
    {
        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        config(['knowledge-embedding.ollama.base_url' => 'http://ollama.test']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $pinned = ['models' => [['name' => $generation['model'], 'digest' => $generation['model_revision']]]];
        $query = fn () => app(OllamaEmbeddingProvider::class)->embedQuery(
            app(EmbeddingEligibilityService::class)->approvedQueryInput('Ubuntu audit logging'),
        );

        foreach ([
            ['ollama.test/api/tags' => Http::response('', 502)],
            ['ollama.test/api/tags' => Http::response($pinned), 'ollama.test/api/embed' => Http::response('', 504)],
        ] as $responses) {
            Http::fake($responses);

            try {
                $query();
                $this->fail('A gateway error must not be accepted.');
            } catch (EmbeddingProviderException $exception) {
                $this->assertSame('The Ollama embedding service is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_ollama_provider_refuses_non_private_destinations(): void
    {
        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        Http::fake();

        $refused = [
            'https://remote.example',
            'http://198.51.100.30:11434',
            'https://198.51.100.30:11434',
            'http://198.51.100.30:11434/relay',
            'http://192.0.2.10.remote.example:11434',
        ];
        foreach ($refused as $baseUrl) {
            config(['knowledge-embedding.ollama.base_url' => $baseUrl]);

            try {
                app(OllamaEmbeddingProvider::class)->embedQuery(
                    app(EmbeddingEligibilityService::class)->approvedQueryInput('Ubuntu audit logging'),
                );
                $this->fail("The provider must not send approved content to {$baseUrl}.");
            } catch (EmbeddingProviderException $exception) {
                $this->assertSame('The Ollama service URL must target the private embedding service.', $exception->getMessage());
            }
        }

        Http::assertSentCount(0);
    }

    public function test_ollama_provider_accepts_a_dedicated_host_on_a_private_address(): void
    {
        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);
        config(['knowledge-embedding.ollama.base_url' => 'http://10.0.0.10:11434']);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $vector = array_fill(0, $generation['dimensions'], 0.0);
        $vector[0] = 1.0;
        Http::fake([
            '10.0.0.10:11434/api/tags' => Http::response([
                'models' => [['name' => $generation['model'], 'digest' => $generation['model_revision']]],
            ]),
            '10.0.0.10:11434/api/embed' => Http::response([
                'model' => $generation['model'],
                'embeddings' => [$vector],
            ]),
        ]);

        $embedding = app(OllamaEmbeddingProvider::class)->embedQuery(
            app(EmbeddingEligibilityService::class)->approvedQueryInput('Ubuntu audit logging'),
        );

        $this->assertSame(1.0, $embedding->vector[0]);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://10.0.0.10:11434/api/embed');
    }
}
