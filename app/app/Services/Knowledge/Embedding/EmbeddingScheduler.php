<?php

namespace App\Services\Knowledge\Embedding;

use App\Jobs\GenerateKnowledgeEmbedding;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEmbeddingWorkItem;
use App\Models\KnowledgeSourceRevision;

class EmbeddingScheduler
{
    public function __construct(
        private readonly EmbeddingGenerationRegistry $registry,
        private readonly EmbeddingEligibilityService $eligibility,
    ) {}

    public function scheduleRevision(KnowledgeSourceRevision $revision, ?int $requestedBy = null): int
    {
        if (! $this->registry->enabled()) {
            return 0;
        }

        return $revision->chunks()
            ->where('chunker_version', (string) config('knowledge-retrieval.chunker_version', '1.0.0'))
            ->orderBy('id')
            ->get()
            ->sum(fn (KnowledgeChunk $chunk): int => $this->scheduleChunk($chunk, $requestedBy) ? 1 : 0);
    }

    public function scheduleChunk(
        KnowledgeChunk $chunk,
        ?int $requestedBy = null,
        bool $retryFailures = false,
        ?string $generationId = null,
        bool $reconcileReady = false,
    ): bool {
        if (! $this->registry->enabled()) {
            return false;
        }
        $chunk->loadMissing('revision.source');
        if (! $chunk->revision) {
            return false;
        }
        $generation = $generationId === null
            ? $this->registry->active()
            : $this->registry->get($generationId);
        $decision = $this->eligibility->forRevision($chunk->revision);
        $work = KnowledgeEmbeddingWorkItem::query()->firstOrCreate(
            ['knowledge_chunk_id' => $chunk->id, 'generation_id' => $generation['id']],
            [
                'status' => $decision->eligible ? KnowledgeEmbeddingWorkItem::PENDING : KnowledgeEmbeddingWorkItem::BLOCKED,
                'policy_version' => $decision->policyVersion,
                'safe_reason_code' => $decision->eligible ? null : $decision->reason,
                'requested_by' => $requestedBy,
            ],
        );

        if ($work->status === KnowledgeEmbeddingWorkItem::READY && ! $reconcileReady) {
            return false;
        }
        if ($work->status === KnowledgeEmbeddingWorkItem::RUNNING && $work->lease_expires_at?->isFuture()) {
            return false;
        }
        if (! $decision->eligible) {
            $work->update([
                'status' => KnowledgeEmbeddingWorkItem::BLOCKED,
                'policy_version' => $decision->policyVersion,
                'safe_reason_code' => $decision->reason,
                'requested_by' => $requestedBy ?? $work->requested_by,
            ]);

            return false;
        }
        $failedOrBlocked = in_array($work->status, [KnowledgeEmbeddingWorkItem::BLOCKED, KnowledgeEmbeddingWorkItem::RETRYABLE_FAILURE, KnowledgeEmbeddingWorkItem::TERMINAL_FAILURE], true);
        if ($failedOrBlocked && ! $retryFailures) {
            return false;
        }
        $work->update([
            'status' => KnowledgeEmbeddingWorkItem::PENDING,
            'policy_version' => $decision->policyVersion,
            'safe_reason_code' => null,
            // Only an explicit operator retry reopens the bounded attempt
            // budget. Ordinary idempotent scheduling cannot erase history.
            'attempt_count' => $failedOrBlocked ? 0 : (int) ($work->attempt_count ?? 0),
            'lease_token' => null,
            'lease_expires_at' => null,
            'next_attempt_at' => null,
            'completed_at' => null,
            'requested_by' => $requestedBy ?? $work->requested_by,
        ]);
        GenerateKnowledgeEmbedding::dispatch((int) $work->id);

        return true;
    }
}
