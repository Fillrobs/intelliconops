<?php

namespace App\Services\Knowledge;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeSourceRevision;
use App\Services\Knowledge\Embedding\EmbeddingScheduler;
use Illuminate\Support\Facades\DB;

class KnowledgeRevisionService
{
    private const REVISION_FIELDS = [
        'title', 'category', 'source_type', 'owner_user_id', 'rbac_group_id', 'valid_from',
        'valid_until', 'provider', 'os_family', 'environment', 'resource_type',
        'data_classification', 'policy_authority', 'validator_key', 'tags', 'content', 'checksum', 'created_by',
    ];

    public function __construct(
        private readonly KnowledgeIngestionService $ingestion,
        private readonly EmbeddingScheduler $embeddings,
    ) {}

    public function sourceContentChanged(AutomationKnowledgeSource $source): bool
    {
        return $source->wasChanged(self::REVISION_FIELDS);
    }

    public function record(AutomationKnowledgeSource $source): KnowledgeSourceRevision
    {
        return DB::transaction(function () use ($source): KnowledgeSourceRevision {
            $locked = AutomationKnowledgeSource::withTrashed()
                ->whereKey($source->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $previous = $locked->currentRevision;
            $nextNumber = ((int) $locked->revisions()->max('revision')) + 1;

            // Approval attaches to an immutable revision. A later revision is only
            // approved when the same change carries explicit approval provenance;
            // otherwise the new content fails closed into review.
            $approved = (bool) $locked->is_approved
                && ($nextNumber === 1 || $source->wasChanged(['is_approved', 'approved_by', 'approved_at']));

            if (! $approved && $locked->is_approved) {
                $compat = ['is_approved' => false, 'approved_by' => null, 'approved_at' => null];
                $locked->forceFill($compat)->saveQuietly();
                $source->forceFill($compat)->syncOriginal();
            }

            $revision = $locked->revisions()->create([
                'revision' => $nextNumber,
                'state' => $approved ? KnowledgeSourceRevision::APPROVED : KnowledgeSourceRevision::REVIEW_REQUIRED,
                'source_type' => $locked->source_type ?? 'manual_standard',
                'title' => $locked->title,
                'category' => $locked->category,
                'provider' => $locked->provider,
                'os_family' => $locked->os_family,
                'environment' => $locked->environment,
                'resource_type' => $locked->resource_type,
                'data_classification' => $locked->data_classification,
                'policy_authority' => $locked->policy_authority,
                'validator_key' => $locked->validator_key,
                'tags' => $locked->tags,
                'content' => $locked->content,
                'checksum' => $locked->checksum,
                'owner_user_id' => $locked->owner_user_id ?? $locked->created_by,
                'rbac_group_id' => $locked->rbac_group_id,
                'valid_from' => $locked->valid_from ?? ($approved ? $locked->approved_at : null),
                'valid_until' => $locked->valid_until,
                'created_by' => $locked->created_by,
                'approved_by' => $approved ? $locked->approved_by : null,
                'approved_at' => $approved ? $locked->approved_at : null,
            ]);

            // Chunks are a deterministic projection of the immutable revision.
            // They are generated for review-required revisions too, but future
            // retrieval must still join through the revision approval boundary.
            $this->ingestion->chunkRevision($revision);

            if ($previous) {
                $previous->update([
                    'state' => KnowledgeSourceRevision::SUPERSEDED,
                    'valid_until' => $locked->updated_at,
                    'superseded_by_id' => $revision->id,
                ]);
            }

            $locked->forceFill(['current_revision_id' => $revision->id])->saveQuietly();
            $source->setAttribute('current_revision_id', $revision->id);
            $source->setRelation('currentRevision', $revision);

            if ($revision->state === KnowledgeSourceRevision::APPROVED) {
                DB::afterCommit(fn () => $this->embeddings->scheduleRevision($revision, $revision->approved_by));
            }

            return $revision;
        });
    }

    public function syncLifecycle(AutomationKnowledgeSource $source): void
    {
        $revision = $source->currentRevision;
        if (! $revision) {
            $this->record($source);

            return;
        }

        if ($source->is_approved) {
            $revision->update([
                'state' => KnowledgeSourceRevision::APPROVED,
                'approved_by' => $source->approved_by,
                'approved_at' => $source->approved_at,
                // Validity restarts at the new approval; it must not silently
                // span a withdrawal gap on re-approval.
                'valid_from' => $source->valid_from ?? $source->approved_at,
                'valid_until' => $source->valid_until,
                'withdrawn_at' => null,
            ]);
            DB::afterCommit(fn () => $this->embeddings->scheduleRevision($revision->fresh(), $source->approved_by));

            return;
        }

        $revision->update([
            'state' => KnowledgeSourceRevision::WITHDRAWN,
            'valid_until' => now(),
            'withdrawn_at' => now(),
        ]);
    }

    public function archive(AutomationKnowledgeSource $source): void
    {
        if (! $source->currentRevision) {
            return;
        }

        $source->currentRevision->update([
            'state' => KnowledgeSourceRevision::WITHDRAWN,
            'valid_until' => now(),
            'withdrawn_at' => now(),
        ]);
        $source->forceFill([
            'is_approved' => false,
            'approved_by' => null,
            'approved_at' => null,
        ])->saveQuietly();
    }

    public function restore(AutomationKnowledgeSource $source): void
    {
        $source->forceFill([
            'is_approved' => false,
            'approved_by' => null,
            'approved_at' => null,
        ])->saveQuietly();

        if (! $source->currentRevision) {
            $this->record($source);

            return;
        }

        $source->currentRevision->update([
            'state' => KnowledgeSourceRevision::REVIEW_REQUIRED,
            'valid_until' => $source->valid_until,
            'withdrawn_at' => null,
        ]);
    }
}
