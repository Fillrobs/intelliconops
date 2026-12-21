<?php

namespace App\Services\Knowledge\Embedding;

use App\Models\KnowledgeChunk;

final class SemanticRetrievalResult
{
    /**
     * @param  array<int, array{chunk: KnowledgeChunk, score: float, distance: float, reasons: array<int, string>, matched_terms: array<int, string>, matched_concepts: array<int, string>}>  $candidates
     */
    public function __construct(
        public readonly array $candidates,
        public readonly ?string $fallbackReason = null,
        public readonly ?string $generationId = null,
        public readonly ?string $model = null,
        public readonly ?string $modelRevision = null,
        public readonly ?string $embeddingProvider = null,
        public readonly ?float $maxDistance = null,
        public readonly array $componentTimings = [],
    ) {}
}
