<?php

namespace App\Services\Knowledge\Embedding\Storage;

use App\Models\KnowledgeChunk;
use App\Services\Knowledge\Embedding\EmbeddingVector;

class UnavailableEmbeddingStorage implements EmbeddingStorageInterface
{
    public function available(): bool
    {
        return false;
    }

    public function has(int $chunkId, array $generation, string $inputChecksum): bool
    {
        return false;
    }

    public function store(KnowledgeChunk $chunk, string $generationId, array $generation, EmbeddingVector $embedding): void
    {
        throw new EmbeddingStorageException('Embedding storage is unavailable on this database connection.');
    }

    public function nearest(array $queryVector, array $generation, ?string $provider, ?string $osFamily, array $overlayGroupIds, int $limit): array
    {
        throw new EmbeddingStorageException('Embedding storage is unavailable on this database connection.');
    }
}
