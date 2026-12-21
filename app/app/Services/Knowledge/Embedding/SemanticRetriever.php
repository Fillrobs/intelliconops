<?php

namespace App\Services\Knowledge\Embedding;

use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageException;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class SemanticRetriever
{
    public function __construct(
        private readonly EmbeddingGenerationRegistry $registry,
        private readonly EmbeddingEligibilityService $eligibility,
        private readonly EmbeddingInputPreprocessor $preprocessor,
        private readonly EmbeddingResultValidator $resultValidator,
        private readonly EmbeddingRolloutScope $rolloutScope,
        private readonly EmbeddingStorageInterface $storage,
        private readonly Container $container,
    ) {}

    /** @param array<int, int> $overlayGroupIds */
    public function retrieve(
        string $prompt,
        ?string $provider,
        ?string $osFamily,
        array $overlayGroupIds,
        ?int $maximum = null,
        bool $allowLocalHybridOverride = false,
    ): SemanticRetrievalResult {
        $timings = [];
        if (! $this->registry->enabled()) {
            return new SemanticRetrievalResult([], 'embedding_disabled', componentTimings: $timings);
        }
        if (! $this->registry->hybridEnabled()
            && ! ($allowLocalHybridOverride && app()->environment('local'))) {
            return new SemanticRetrievalResult([], 'hybrid_disabled', componentTimings: $timings);
        }
        try {
            $rolloutGroupIds = $this->rolloutScope->queryOverlayGroupIds($overlayGroupIds);
        } catch (EmbeddingRolloutScopeException) {
            return $this->failure('rollout_scope_configuration_invalid', timings: $timings);
        }
        if ($rolloutGroupIds === null) {
            return new SemanticRetrievalResult([], 'rollout_scope_not_enabled', componentTimings: $timings);
        }
        $overlayGroupIds = $rolloutGroupIds;

        $componentStarted = hrtime(true);
        $decision = $this->eligibility->forQuery($prompt);
        $timings['semantic_eligibility_ms'] = $this->elapsed($componentStarted);
        if (! $decision->eligible) {
            return new SemanticRetrievalResult(
                [],
                $decision->reason ?? 'query_ineligible',
                componentTimings: $timings,
            );
        }

        try {
            $generation = $this->registry->active();
        } catch (InvalidArgumentException) {
            return $this->failure('invalid_embedding_generation', timings: $timings);
        }

        $componentStarted = hrtime(true);
        try {
            if (! $this->storage->available()) {
                $timings['vector_availability_ms'] = $this->elapsed($componentStarted);

                return $this->failure('vector_storage_unavailable', $generation, $timings);
            }
        } catch (Throwable) {
            $timings['vector_availability_ms'] = $this->elapsed($componentStarted);

            return $this->failure('vector_storage_error', $generation, $timings);
        }
        $timings['vector_availability_ms'] = $this->elapsed($componentStarted);

        $componentStarted = hrtime(true);
        try {
            $input = $this->eligibility->approvedQueryInput($prompt);
            $input = $this->preprocessor->prepare($input, $generation);
        } catch (InvalidArgumentException) {
            $timings['query_preprocessing_ms'] = $this->elapsed($componentStarted);

            return $this->failure('invalid_embedding_input', $generation, $timings);
        }
        $timings['query_preprocessing_ms'] = $this->elapsed($componentStarted);

        if ($this->circuitIsOpen($generation['id'])) {
            return $this->failure('provider_circuit_open', $generation, $timings);
        }

        $componentStarted = hrtime(true);
        try {
            $embedding = $this->container->make(EmbeddingProviderInterface::class)->embedQuery($input);
            $this->resultValidator->assertMatches($embedding, $generation, $input);
        } catch (EmbeddingProviderException) {
            $timings['query_embedding_ms'] = $this->elapsed($componentStarted);
            $this->recordProviderFailure($generation['id']);

            return $this->failure('provider_unavailable', $generation, $timings);
        } catch (InvalidArgumentException) {
            $timings['query_embedding_ms'] = $this->elapsed($componentStarted);

            return $this->failure('invalid_embedding_result', $generation, $timings);
        } catch (Throwable) {
            $timings['query_embedding_ms'] = $this->elapsed($componentStarted);
            $this->recordProviderFailure($generation['id']);

            return $this->failure('provider_error', $generation, $timings);
        }
        $timings['query_embedding_ms'] = $this->elapsed($componentStarted);
        $this->clearProviderFailures($generation['id']);

        $maximum = max(1, min($maximum ?? (int) config('knowledge-retrieval.max_candidates', 50), 500));
        $componentStarted = hrtime(true);
        try {
            $matches = $this->storage->nearest(
                $embedding->vector,
                $generation,
                $provider,
                $osFamily,
                $overlayGroupIds,
                $maximum,
            );
        } catch (EmbeddingStorageException) {
            $timings['vector_search_ms'] = $this->elapsed($componentStarted);

            return $this->failure('vector_storage_error', $generation, $timings);
        } catch (Throwable) {
            $timings['vector_search_ms'] = $this->elapsed($componentStarted);

            return $this->failure('vector_storage_error', $generation, $timings);
        }
        $timings['vector_search_ms'] = $this->elapsed($componentStarted);

        $qualified = array_values(array_filter(
            $matches,
            static fn (array $match): bool => $match['distance'] <= $generation['max_distance'],
        ));
        $fallbackReason = match (true) {
            $qualified !== [] => null,
            $matches !== [] => 'below_relevance_threshold',
            default => 'no_semantic_matches',
        };

        return new SemanticRetrievalResult(array_map(static fn (array $match): array => [
            'chunk' => $match['chunk'],
            'score' => 1.0 - $match['distance'],
            'distance' => $match['distance'],
            'reasons' => ['approved scoped semantic match'],
            'matched_terms' => [],
            'matched_concepts' => [],
        ], $qualified), $fallbackReason, $generation['id'], $generation['model'], $generation['model_revision'], $generation['driver'], $generation['max_distance'], $timings);
    }

    /**
     * @param  array<string, mixed>|null  $generation
     * @param  array<string, float>  $timings
     */
    private function failure(string $reason, ?array $generation = null, array $timings = []): SemanticRetrievalResult
    {
        $generationId = is_array($generation) ? (string) $generation['id'] : null;
        try {
            Log::warning('Semantic retrieval unavailable.', [
                'reason' => $reason,
                'generation_id' => $generationId,
            ]);
        } catch (Throwable) {
            // Optional semantic retrieval must still fall back when the log
            // sink is unavailable.
        }

        return new SemanticRetrievalResult(
            [],
            $reason,
            $generationId,
            is_array($generation) ? (string) $generation['model'] : null,
            is_array($generation) ? (string) $generation['model_revision'] : null,
            is_array($generation) ? (string) $generation['driver'] : null,
            is_array($generation) ? (float) $generation['max_distance'] : null,
            $timings,
        );
    }

    private function circuitIsOpen(string $generationId): bool
    {
        try {
            $state = Cache::get($this->circuitKey($generationId), []);

            return is_array($state) && (int) ($state['open_until'] ?? 0) > now()->timestamp;
        } catch (Throwable) {
            return false;
        }
    }

    private function recordProviderFailure(string $generationId): void
    {
        try {
            $key = $this->circuitKey($generationId);
            $state = Cache::get($key, []);
            $failures = (int) ($state['failures'] ?? 0) + 1;
            $threshold = max(1, (int) config('knowledge-embedding.circuit.failure_threshold', 3));
            $cooldown = max(1, (int) config('knowledge-embedding.circuit.cooldown_seconds', 30));
            Cache::put($key, [
                'failures' => $failures,
                'open_until' => $failures >= $threshold ? now()->addSeconds($cooldown)->timestamp : null,
            ], $cooldown);
        } catch (Throwable) {
            // The circuit is an additional resilience guard. Cache failure must
            // not prevent the lexical fallback path.
        }
    }

    private function clearProviderFailures(string $generationId): void
    {
        try {
            Cache::forget($this->circuitKey($generationId));
        } catch (Throwable) {
            // A successful result remains usable even if cache cleanup fails.
        }
    }

    private function circuitKey(string $generationId): string
    {
        return 'knowledge:semantic-circuit:'.hash('sha256', $generationId);
    }

    private function elapsed(int $started): float
    {
        return round((hrtime(true) - $started) / 1_000_000, 3);
    }
}
