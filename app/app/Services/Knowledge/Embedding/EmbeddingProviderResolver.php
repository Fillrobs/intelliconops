<?php

namespace App\Services\Knowledge\Embedding;

use Illuminate\Contracts\Container\Container;

/**
 * Resolves a provider for an explicitly selected generation.
 *
 * Interactive retrieval always uses the active generation. Backfills may use
 * a registered inactive candidate generation so it can be completed and
 * evaluated before the active pointer is switched.
 */
class EmbeddingProviderResolver
{
    public function __construct(
        private readonly EmbeddingGenerationRegistry $registry,
        private readonly Container $container,
    ) {}

    /** @param array<string, mixed> $generation */
    public function forGeneration(array $generation): EmbeddingProviderInterface
    {
        if ($generation['id'] === $this->registry->active()['id']) {
            return $this->container->make(EmbeddingProviderInterface::class);
        }

        return match ($generation['driver']) {
            'deterministic' => (string) config('app.env') === 'production'
                ? throw new EmbeddingProviderException('The deterministic embedding provider cannot be selected in production.')
                : $this->container->makeWith(DeterministicEmbeddingProvider::class, ['generationId' => $generation['id']]),
            'ollama' => $this->container->makeWith(OllamaEmbeddingProvider::class, ['generationId' => $generation['id']]),
            default => throw new EmbeddingProviderException("Unknown embedding driver [{$generation['driver']}]."),
        };
    }
}
