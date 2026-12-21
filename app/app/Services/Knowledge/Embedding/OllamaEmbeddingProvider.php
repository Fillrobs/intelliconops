<?php

namespace App\Services\Knowledge\Embedding;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class OllamaEmbeddingProvider implements EmbeddingProviderInterface
{
    public function __construct(
        private readonly EmbeddingGenerationRegistry $registry,
        private readonly ?string $generationId = null,
    ) {}

    public function embedDocument(ApprovedEmbeddingInput $input): EmbeddingVector
    {
        return $this->embed($input, 'document');
    }

    public function embedQuery(ApprovedEmbeddingInput $input): EmbeddingVector
    {
        return $this->embed($input, 'query');
    }

    public function name(): string
    {
        return 'ollama';
    }

    private function embed(ApprovedEmbeddingInput $input, string $expectedKind): EmbeddingVector
    {
        if ($input->kind !== $expectedKind) {
            throw new EmbeddingProviderException("Expected an approved {$expectedKind} embedding input.");
        }

        $generation = $this->generationId === null
            ? $this->registry->active()
            : $this->registry->get($this->generationId);
        if ($generation['driver'] !== $this->name()) {
            throw new EmbeddingProviderException('The selected embedding generation is not configured for Ollama.');
        }

        $baseUrl = rtrim((string) config('knowledge-embedding.ollama.base_url', ''), '/');
        $connectTimeout = max(1, (int) config('knowledge-embedding.ollama.connect_timeout_seconds', 2));
        $timeout = max($connectTimeout, (int) config('knowledge-embedding.ollama.timeout_seconds', 20));
        if (! $this->isPrivateDestination($baseUrl)) {
            throw new EmbeddingProviderException('The Ollama service URL must target the private embedding service.');
        }

        try {
            $client = Http::acceptJson()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout);
            $this->assertPinnedModel($this->reachable($client->get($baseUrl.'/api/tags')), $generation);

            $response = $this->reachable($client->post($baseUrl.'/api/embed', [
                'model' => $generation['model'],
                'input' => [$input->text],
                'truncate' => false,
                'keep_alive' => '5m',
            ]));
            $this->assertPinnedModel($this->reachable($client->get($baseUrl.'/api/tags')), $generation);
        } catch (ConnectionException) {
            throw new EmbeddingProviderException('The Ollama embedding service is unavailable.');
        }

        $embeddings = $response->json('embeddings');
        $vector = is_array($embeddings) ? ($embeddings[0] ?? null) : null;
        if (! $response->successful()
            || $response->json('model') !== $generation['model']
            || ! is_array($vector)
            || count($vector) !== $generation['dimensions']
            || $this->containsNonNumericValues($vector)) {
            throw new EmbeddingProviderException('Ollama returned an invalid embedding response.');
        }

        $values = array_map(static fn (int|float $value): float => (float) $value, array_values($vector));
        if ($generation['normalisation'] === 'l2') {
            $normSquared = array_sum(array_map(static fn (float $value): float => $value ** 2, $values));
            if ($normSquared <= 0.0) {
                throw new EmbeddingProviderException('Ollama returned an invalid embedding vector.');
            }
            $norm = sqrt($normSquared);
            $values = array_map(static fn (float $value): float => $value / $norm, $values);
        } elseif ($generation['normalisation'] !== 'none') {
            throw new EmbeddingProviderException('The selected Ollama generation has an unsupported normalisation profile.');
        }

        try {
            return new EmbeddingVector(
                vector: $values,
                dimensions: $generation['dimensions'],
                model: $generation['model'],
                modelRevision: $generation['model_revision'],
                inputChecksum: $input->checksum,
                provider: $this->name(),
            );
        } catch (\InvalidArgumentException) {
            throw new EmbeddingProviderException('Ollama returned an invalid embedding vector.');
        }
    }

    /**
     * Approved content may go only to the local Compose service or to a
     * dedicated embedding host addressed by a private IPv4 literal, which is
     * routable only over the private tunnel between owner-controlled hosts.
     */
    private function isPrivateDestination(string $baseUrl): bool
    {
        $allowedBaseUrls = ['http://ollama-embeddings:11434'];
        if ((string) config('app.env') === 'testing') {
            $allowedBaseUrls[] = 'http://ollama.test';
        }
        if (in_array($baseUrl, $allowedBaseUrls, true)) {
            return true;
        }

        if (! preg_match('/\Ahttp:\/\/(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}\z/', $baseUrl, $matches)) {
            return false;
        }

        return filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) === false;
    }

    /**
     * A gateway in front of the service answers 502, 503 or 504 when Ollama is
     * down or restarting. That is an outage, not a model or response fault.
     */
    private function reachable(Response $response): Response
    {
        if (in_array($response->status(), [502, 503, 504], true)) {
            throw new EmbeddingProviderException('The Ollama embedding service is unavailable.');
        }

        return $response;
    }

    /** @param array<string, mixed> $generation */
    private function assertPinnedModel(Response $response, array $generation): void
    {
        $models = $response->json('models');
        $installed = is_array($models)
            ? collect($models)->first(fn (mixed $model): bool => is_array($model) && ($model['name'] ?? null) === $generation['model'])
            : null;
        $digest = is_array($installed) ? ($installed['digest'] ?? null) : null;
        if (! $response->successful()
            || ! is_string($digest)
            || ! preg_match('/\A(?:sha256:)?([a-f0-9]{64})\z/', $digest, $matches)
            || ! hash_equals($generation['model_revision'], 'sha256:'.$matches[1])) {
            throw new EmbeddingProviderException('The installed Ollama model does not match the pinned generation.');
        }
    }

    /** @param array<int, mixed> $vector */
    private function containsNonNumericValues(array $vector): bool
    {
        foreach ($vector as $value) {
            if (! is_int($value) && ! is_float($value)) {
                return true;
            }
        }

        return false;
    }
}
