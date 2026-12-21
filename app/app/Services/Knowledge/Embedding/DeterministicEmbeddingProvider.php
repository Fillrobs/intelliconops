<?php

namespace App\Services\Knowledge\Embedding;

/**
 * Deterministic fixture embedding provider for tests and local development.
 *
 * Produces reproducible, dimension-correct vectors from text by hashing
 * tokens into the pinned generation space. It is NOT a semantic model and
 * must never be used in production (ADR 0003: automated CI uses the fixture
 * provider only). Behaviour is intentionally identical for documents and
 * queries so tests can assert plumbing without depending on model quality.
 */
class DeterministicEmbeddingProvider implements EmbeddingProviderInterface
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
        return 'deterministic';
    }

    private function embed(ApprovedEmbeddingInput $input, string $expectedKind): EmbeddingVector
    {
        if ((string) config('app.env') === 'production') {
            throw new EmbeddingProviderException('The deterministic embedding provider must not be used in production.');
        }

        if ($input->kind !== $expectedKind) {
            throw new EmbeddingProviderException("Expected an approved {$expectedKind} embedding input.");
        }

        $generation = $this->generationId === null
            ? $this->registry->active()
            : $this->registry->get($this->generationId);
        $dimensions = $generation['dimensions'];
        $vector = array_fill(0, $dimensions, 0.0);

        foreach ($this->tokens($input->text) as $token) {
            $hash = hash('sha256', $token);
            $index = (int) hexdec(substr($hash, 0, 8)) % $dimensions;
            $sign = ((int) hexdec(substr($hash, 8, 2)) % 2) === 0 ? 1.0 : -1.0;
            $weight = 1.0 + ((int) hexdec(substr($hash, 10, 2)) % 3);
            $vector[$index] += $sign * $weight;
        }

        $norm = 0.0;
        foreach ($vector as $value) {
            $norm += $value * $value;
        }
        $norm = sqrt($norm);

        if ($norm > 0.0) {
            $vector = array_map(fn (float $value): float => $value / $norm, $vector);
        }

        return new EmbeddingVector(
            vector: $vector,
            dimensions: $dimensions,
            model: $generation['model'],
            modelRevision: $generation['model_revision'],
            inputChecksum: $input->checksum,
            provider: $this->name(),
        );
    }

    /** @return array<int, string> */
    private function tokens(string $text): array
    {
        return array_values(array_filter(
            preg_split('/[^\p{L}\p{N}_-]+/u', mb_strtolower($text)) ?: [],
            fn (string $token): bool => $token !== '',
        ));
    }
}
