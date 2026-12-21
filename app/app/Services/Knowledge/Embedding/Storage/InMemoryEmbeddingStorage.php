<?php

namespace App\Services\Knowledge\Embedding\Storage;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSourceRevision;
use App\Services\Knowledge\Embedding\EmbeddingVector;

class InMemoryEmbeddingStorage implements EmbeddingStorageInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $vectors = [];

    public function available(): bool
    {
        return (string) config('app.env') === 'testing';
    }

    public function has(int $chunkId, array $generation, string $inputChecksum): bool
    {
        $stored = $this->vectors[$this->key($chunkId, $generation['id'])] ?? null;
        if (! is_array($stored)) {
            return false;
        }
        if (! hash_equals((string) $stored['input_checksum'], $inputChecksum)
            || $stored['provider'] !== $generation['driver']
            || $stored['model'] !== $generation['model']
            || $stored['model_revision'] !== $generation['model_revision']
            || $stored['dimensions'] !== $generation['dimensions']
            || $stored['preprocessing_profile'] !== $generation['preprocessing_profile']
            || $stored['eligibility_policy_version'] !== $generation['eligibility_policy_version']) {
            throw new EmbeddingGenerationMismatchException('An incompatible immutable embedding already exists for this chunk generation.');
        }

        return true;
    }

    public function store(KnowledgeChunk $chunk, string $generationId, array $generation, EmbeddingVector $embedding): void
    {
        if (! $this->available()) {
            throw new EmbeddingStorageException('In-memory embedding storage is test-only.');
        }
        $key = $this->key((int) $chunk->id, $generationId);
        $existing = $this->vectors[$key] ?? null;
        if (is_array($existing)) {
            $this->has((int) $chunk->id, [
                ...$generation,
                'id' => $generationId,
                'driver' => $embedding->provider,
                'model' => $embedding->model,
                'model_revision' => $embedding->modelRevision,
                'dimensions' => $embedding->dimensions,
            ], $embedding->inputChecksum);

            return;
        }
        $this->vectors[$key] = [
            'knowledge_chunk_id' => (int) $chunk->id,
            'generation_id' => $generationId,
            'provider' => $embedding->provider,
            'model' => $embedding->model,
            'model_revision' => $embedding->modelRevision,
            'input_checksum' => $embedding->inputChecksum,
            'dimensions' => $embedding->dimensions,
            'preprocessing_profile' => $generation['preprocessing_profile'],
            'eligibility_policy_version' => $generation['eligibility_policy_version'],
            'vector' => $embedding->vector,
        ];
    }

    public function nearest(
        array $queryVector,
        array $generation,
        ?string $provider,
        ?string $osFamily,
        array $overlayGroupIds,
        int $limit,
    ): array {
        if (! $this->available()) {
            throw new EmbeddingStorageException('In-memory embedding storage is test-only.');
        }
        if (count($queryVector) !== (int) $generation['dimensions'] || $limit < 1) {
            return [];
        }

        $permitted = array_values((array) config('knowledge-embedding.eligibility.permitted', []));
        $matches = [];
        foreach ($this->vectors as $stored) {
            if ($stored['generation_id'] !== $generation['id']
                || $stored['provider'] !== $generation['driver']
                || $stored['model'] !== $generation['model']
                || $stored['model_revision'] !== $generation['model_revision']
                || $stored['dimensions'] !== $generation['dimensions']
                || $stored['preprocessing_profile'] !== $generation['preprocessing_profile']
                || $stored['eligibility_policy_version'] !== $generation['eligibility_policy_version']) {
                continue;
            }

            $chunk = KnowledgeChunk::query()->with(['revision.source'])->find($stored['knowledge_chunk_id']);
            $revision = $chunk?->revision;
            $source = $revision?->source;
            if (! $chunk
                || ! $revision
                || ! $source
                || $chunk->chunker_version !== (string) config('knowledge-retrieval.chunker_version', '1.0.0')
                || $revision->state !== KnowledgeSourceRevision::APPROVED
                || ! in_array($revision->data_classification, $permitted, true)
                || ! $source->is_approved
                || $source->trashed()
                || (int) $source->current_revision_id !== (int) $revision->id
                || ($revision->valid_from && $revision->valid_from->isFuture())
                || ($revision->valid_until && $revision->valid_until->isPast())
                || ($revision->rbac_group_id !== null && ! in_array((int) $revision->rbac_group_id, $overlayGroupIds, true))
                || ($provider !== null && $revision->provider !== null && $revision->provider !== $provider)
                || ($osFamily !== null && $revision->os_family !== null && $revision->os_family !== $osFamily)) {
                continue;
            }

            $matches[] = [
                'chunk' => $chunk,
                'distance' => $this->cosineDistance($queryVector, $stored['vector']),
            ];
        }

        usort($matches, static fn (array $left, array $right): int => $left['distance'] <=> $right['distance']
            ?: $left['chunk']->id <=> $right['chunk']->id);

        return array_slice($matches, 0, $limit);
    }

    /** @param array<int, float> $left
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

    private function key(int $chunkId, string $generationId): string
    {
        return $chunkId.'|'.$generationId;
    }
}
