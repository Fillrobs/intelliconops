<?php

namespace App\Services\Knowledge\Embedding\Storage;

use App\Models\KnowledgeChunk;
use App\Services\Knowledge\Embedding\EmbeddingVector;

interface EmbeddingStorageInterface
{
    public function available(): bool;

    /** @param array<string, mixed> $generation */
    public function has(int $chunkId, array $generation, string $inputChecksum): bool;

    /** @param array<string, mixed> $generation */
    public function store(
        KnowledgeChunk $chunk,
        string $generationId,
        array $generation,
        EmbeddingVector $embedding,
    ): void;

    /**
     * @param  array<int, float>  $queryVector
     * @param  array<string, mixed>  $generation
     * @param  array<int, int>  $overlayGroupIds
     * @return array<int, array{chunk: KnowledgeChunk, distance: float}>
     */
    public function nearest(
        array $queryVector,
        array $generation,
        ?string $provider,
        ?string $osFamily,
        array $overlayGroupIds,
        int $limit,
    ): array;
}
