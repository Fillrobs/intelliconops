<?php

namespace App\Services\Knowledge\Embedding\Storage;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSourceRevision;
use App\Services\Knowledge\Embedding\EmbeddingVector;
use Illuminate\Support\Facades\DB;

class PostgresEmbeddingStorage implements EmbeddingStorageInterface
{
    public function available(): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            return false;
        }

        return DB::selectOne("SELECT to_regclass('public.knowledge_embeddings') AS relation")?->relation !== null;
    }

    public function has(int $chunkId, array $generation, string $inputChecksum): bool
    {
        if (! $this->available()) {
            return false;
        }
        $row = DB::selectOne(
            'SELECT input_checksum, provider, model, model_revision, dimensions, preprocessing_profile, eligibility_policy_version FROM knowledge_embeddings WHERE knowledge_chunk_id = ? AND generation_id = ?',
            [$chunkId, $generation['id']],
        );
        if (! $row) {
            return false;
        }
        if (! hash_equals((string) $row->input_checksum, $inputChecksum)
            || (string) $row->provider !== $generation['driver']
            || (string) $row->model !== $generation['model']
            || (string) $row->model_revision !== $generation['model_revision']
            || (int) $row->dimensions !== $generation['dimensions']
            || (string) $row->preprocessing_profile !== $generation['preprocessing_profile']
            || (string) $row->eligibility_policy_version !== $generation['eligibility_policy_version']) {
            throw new EmbeddingGenerationMismatchException('An incompatible immutable embedding already exists for this chunk generation.');
        }

        return true;
    }

    public function store(KnowledgeChunk $chunk, string $generationId, array $generation, EmbeddingVector $embedding): void
    {
        if (! $this->available()) {
            throw new EmbeddingStorageException('PostgreSQL vector storage is not provisioned.');
        }

        DB::insert(<<<'SQL'
            INSERT INTO knowledge_embeddings (
                knowledge_chunk_id, generation_id, provider, model, model_revision,
                dimensions, preprocessing_profile, eligibility_policy_version,
                input_checksum, vector, generated_at, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS vector), CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
            ON CONFLICT (knowledge_chunk_id, generation_id) DO NOTHING
            SQL, [
            $chunk->id,
            $generationId,
            $embedding->provider,
            $embedding->model,
            $embedding->modelRevision,
            $embedding->dimensions,
            $generation['preprocessing_profile'],
            $generation['eligibility_policy_version'],
            $embedding->inputChecksum,
            $this->literal($embedding->vector),
        ]);

        $stored = DB::selectOne(
            'SELECT input_checksum, provider, model, model_revision, dimensions, preprocessing_profile, eligibility_policy_version FROM knowledge_embeddings WHERE knowledge_chunk_id = ? AND generation_id = ?',
            [$chunk->id, $generationId],
        );
        if (! $stored
            || ! hash_equals((string) $stored->input_checksum, $embedding->inputChecksum)
            || (string) $stored->provider !== $embedding->provider
            || (string) $stored->model !== $embedding->model
            || (string) $stored->model_revision !== $embedding->modelRevision
            || (int) $stored->dimensions !== $embedding->dimensions
            || (string) $stored->preprocessing_profile !== (string) $generation['preprocessing_profile']
            || (string) $stored->eligibility_policy_version !== (string) $generation['eligibility_policy_version']) {
            throw new EmbeddingGenerationMismatchException('An incompatible immutable embedding already exists for this chunk generation.');
        }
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
            throw new EmbeddingStorageException('PostgreSQL vector storage is not provisioned.');
        }
        if (count($queryVector) !== (int) $generation['dimensions'] || $limit < 1) {
            return [];
        }

        $permitted = array_values((array) config('knowledge-embedding.eligibility.permitted', []));
        if ($permitted === []) {
            return [];
        }

        $query = KnowledgeChunk::query()
            ->select('knowledge_chunks.*')
            ->selectRaw('(knowledge_embeddings.vector <=> CAST(? AS vector)) AS semantic_distance', [$this->literal($queryVector)])
            ->join('knowledge_embeddings', function ($join) use ($generation): void {
                $join->on('knowledge_embeddings.knowledge_chunk_id', '=', 'knowledge_chunks.id')
                    ->where('knowledge_embeddings.generation_id', $generation['id'])
                    ->where('knowledge_embeddings.provider', $generation['driver'])
                    ->where('knowledge_embeddings.model', $generation['model'])
                    ->where('knowledge_embeddings.model_revision', $generation['model_revision'])
                    ->where('knowledge_embeddings.dimensions', $generation['dimensions'])
                    ->where('knowledge_embeddings.preprocessing_profile', $generation['preprocessing_profile'])
                    ->where('knowledge_embeddings.eligibility_policy_version', $generation['eligibility_policy_version']);
            })
            ->join('knowledge_source_revisions as revisions', 'revisions.id', '=', 'knowledge_chunks.knowledge_source_revision_id')
            ->join('automation_knowledge_sources as sources', 'sources.id', '=', 'revisions.automation_knowledge_source_id')
            ->with(['revision.source'])
            ->where('knowledge_chunks.chunker_version', (string) config('knowledge-retrieval.chunker_version', '1.0.0'))
            ->where('revisions.state', KnowledgeSourceRevision::APPROVED)
            ->whereIn('revisions.data_classification', $permitted)
            ->where('sources.is_approved', true)
            ->whereNull('sources.deleted_at')
            ->whereColumn('sources.current_revision_id', 'revisions.id')
            ->where(fn ($validity) => $validity->whereNull('revisions.valid_from')->orWhere('revisions.valid_from', '<=', now()))
            ->where(fn ($validity) => $validity->whereNull('revisions.valid_until')->orWhere('revisions.valid_until', '>', now()))
            ->where(function ($scope) use ($overlayGroupIds): void {
                $scope->whereNull('revisions.rbac_group_id');
                if ($overlayGroupIds !== []) {
                    $scope->orWhereIn('revisions.rbac_group_id', $overlayGroupIds);
                }
            })
            ->when($provider, fn ($scope) => $scope->where(fn ($providerScope) => $providerScope->whereNull('revisions.provider')->orWhere('revisions.provider', $provider)))
            ->when($osFamily, fn ($scope) => $scope->where(fn ($osScope) => $osScope->whereNull('revisions.os_family')->orWhere('revisions.os_family', $osFamily)))
            ->orderBy('semantic_distance')
            ->orderBy('knowledge_chunks.id')
            ->limit($limit);

        try {
            return $query->get()->map(fn (KnowledgeChunk $chunk): array => [
                'chunk' => $chunk,
                'distance' => (float) $chunk->getAttribute('semantic_distance'),
            ])->all();
        } catch (\Throwable) {
            throw new EmbeddingStorageException('PostgreSQL semantic search failed.');
        }
    }

    /** @param array<int, float> $vector */
    private function literal(array $vector): string
    {
        return json_encode(array_values($vector), JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
