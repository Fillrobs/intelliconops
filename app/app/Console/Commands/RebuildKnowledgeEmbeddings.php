<?php

namespace App\Console\Commands;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEmbeddingWorkItem;
use App\Models\KnowledgeSourceRevision;
use App\Services\Knowledge\Embedding\EmbeddingEligibilityService;
use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingRolloutScope;
use App\Services\Knowledge\Embedding\EmbeddingRolloutScopeException;
use App\Services\Knowledge\Embedding\EmbeddingScheduler;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use Illuminate\Console\Command;

class RebuildKnowledgeEmbeddings extends Command
{
    protected $signature = 'automation-knowledge:rebuild-embeddings
        {--generation= : Approved generation ID; defaults to the active generation}
        {--rbac-group= : Explicit overlay group ID; omit for global knowledge only}
        {--after=0 : Resume after this knowledge chunk ID}
        {--limit=100 : Maximum chunks to examine (1-1000)}
        {--batch=25 : Processing batch size (1-100)}
        {--retry-failures : Re-evaluate blocked/failed work items}
        {--reconcile-ready : Revalidate ready work against immutable generation metadata}
        {--dry-run : Report candidates without provider calls, queueing or writes}';

    protected $description = 'Resumably schedule approved Automation Knowledge chunks for embedding';

    public function handle(
        EmbeddingGenerationRegistry $registry,
        EmbeddingEligibilityService $eligibility,
        EmbeddingRolloutScope $rolloutScope,
        EmbeddingScheduler $scheduler,
        EmbeddingStorageInterface $storage,
    ): int {
        $generation = trim((string) ($this->option('generation') ?: $registry->active()['id']));
        try {
            $definition = $registry->get($generation);
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $limit = (int) $this->option('limit');
        $batch = (int) $this->option('batch');
        $after = max(0, (int) $this->option('after'));
        if ($limit < 1 || $limit > 1000 || $batch < 1 || $batch > 100) {
            $this->error('Limit must be 1-1000 and batch must be 1-100.');

            return self::FAILURE;
        }
        $group = $this->option('rbac-group');
        $groupId = $group === null ? null : (int) $group;
        if ($group !== null && $groupId < 1) {
            $this->error('The explicit RBAC group must be a positive integer ID.');

            return self::FAILURE;
        }
        try {
            $scopeAllowed = $rolloutScope->allowsRebuildScope($groupId);
        } catch (EmbeddingRolloutScopeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        if (! $scopeAllowed) {
            $this->error('The requested rollout scope is not enabled in KNOWLEDGE_EMBEDDING_ROLLOUT_SCOPES.');

            return self::FAILURE;
        }
        if (! $this->option('dry-run') && ! $registry->enabled()) {
            $this->error('Embedding generation is disabled. Dry-run remains available.');

            return self::FAILURE;
        }
        if (! $this->option('dry-run') && ! $storage->available()) {
            $this->error('Embedding storage is unavailable. Provision the approved storage before scheduling work.');

            return self::FAILURE;
        }

        $chunks = KnowledgeChunk::query()
            ->with('revision.source')
            ->where('id', '>', $after)
            ->where('chunker_version', (string) config('knowledge-retrieval.chunker_version', '1.0.0'))
            ->whereHas('revision', function ($revision) use ($groupId): void {
                $revision->where('state', KnowledgeSourceRevision::APPROVED)
                    ->where(fn ($validity) => $validity->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
                    ->where(fn ($validity) => $validity->whereNull('valid_until')->orWhere('valid_until', '>', now()))
                    ->where('rbac_group_id', $groupId)
                    ->whereHas('source', fn ($source) => $source->whereNull('deleted_at')
                        ->whereColumn('automation_knowledge_sources.current_revision_id', 'knowledge_source_revisions.id'));
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $summary = ['examined' => 0, 'eligible' => 0, 'scheduled' => 0, 'blocked' => 0, 'skipped' => 0];
        foreach ($chunks->chunk($batch) as $chunkBatch) {
            foreach ($chunkBatch as $chunk) {
                $summary['examined']++;
                $decision = $eligibility->forRevision($chunk->revision);
                if (! $decision->eligible) {
                    $summary['blocked']++;

                    continue;
                }
                $summary['eligible']++;
                if ($this->option('dry-run')) {
                    continue;
                }
                if ($scheduler->scheduleChunk(
                    $chunk,
                    retryFailures: (bool) $this->option('retry-failures'),
                    generationId: $generation,
                    reconcileReady: (bool) $this->option('reconcile-ready'),
                )) {
                    $summary['scheduled']++;
                } else {
                    $summary['skipped']++;
                }
            }
        }

        $statusCounts = KnowledgeEmbeddingWorkItem::query()
            ->where('generation_id', $generation)
            ->whereIn('knowledge_chunk_id', $chunks->pluck('id'))
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $successful = (int) ($statusCounts[KnowledgeEmbeddingWorkItem::READY] ?? 0);
        $failed = (int) ($statusCounts[KnowledgeEmbeddingWorkItem::RETRYABLE_FAILURE] ?? 0)
            + (int) ($statusCounts[KnowledgeEmbeddingWorkItem::TERMINAL_FAILURE] ?? 0);
        $pending = (int) ($statusCounts[KnowledgeEmbeddingWorkItem::PENDING] ?? 0)
            + (int) ($statusCounts[KnowledgeEmbeddingWorkItem::RUNNING] ?? 0);
        $this->line(json_encode([
            ...$summary,
            'successful' => $successful,
            'failed' => $failed,
            'outstanding' => $pending + $failed,
            'last_chunk_id' => $chunks->last()?->id,
            'generation_id' => $generation,
            'scope' => $groupId ? "rbac_group:{$groupId}" : 'global',
            'dry_run' => (bool) $this->option('dry-run'),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
