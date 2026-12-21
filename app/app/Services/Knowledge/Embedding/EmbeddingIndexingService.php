<?php

namespace App\Services\Knowledge\Embedding;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeEmbeddingWorkItem;
use App\Models\KnowledgeSourceRevision;
use App\Services\Knowledge\Embedding\Storage\EmbeddingGenerationMismatchException;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageException;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class EmbeddingIndexingService
{
    public function __construct(
        private readonly EmbeddingGenerationRegistry $registry,
        private readonly EmbeddingEligibilityService $eligibility,
        private readonly EmbeddingInputPreprocessor $preprocessor,
        private readonly EmbeddingResultValidator $resultValidator,
        private readonly EmbeddingStorageInterface $storage,
        private readonly EmbeddingProviderResolver $providers,
    ) {}

    public function process(int $workItemId): void
    {
        $claim = $this->claim($workItemId);
        if ($claim === null) {
            return;
        }
        [$work, $leaseToken] = $claim;

        try {
            $work->loadMissing('chunk.revision.source');
            $chunk = $work->chunk;
            $revision = $chunk?->revision;
            if (! $chunk || ! $revision) {
                $this->terminal($work, $leaseToken, 'missing_source_revision');

                return;
            }
            $generation = $this->registry->get($work->generation_id);
            $decision = $this->eligibility->forRevision($revision);
            if (! $decision->eligible) {
                $this->blocked($work, $leaseToken, $decision->reason ?? 'eligibility_denied', $decision->policyVersion);

                return;
            }
            $input = $this->eligibility->approvedDocumentInput($revision, (string) $chunk->content);
            $input = $this->preprocessor->prepare($input, $generation);
            try {
                if (! $this->storage->available()) {
                    $this->logFailure($work, 'vector_storage_unavailable');
                    $this->blocked($work, $leaseToken, 'vector_storage_unavailable', $decision->policyVersion);

                    return;
                }
                $hasEmbedding = $this->storage->has((int) $chunk->id, $generation, $input->checksum);
            } catch (EmbeddingGenerationMismatchException) {
                $this->logFailure($work, 'generation_metadata_mismatch');
                $this->blocked($work, $leaseToken, 'generation_metadata_mismatch', $decision->policyVersion);

                return;
            } catch (Throwable) {
                throw new EmbeddingStorageException('Embedding storage lookup failed.');
            }
            if ($hasEmbedding) {
                $this->ready($work, $leaseToken, $decision->policyVersion);

                return;
            }

            // Resolve the provider only after the feature flag and all eligibility
            // gates pass. Disabled or ineligible work must never initialise a
            // provider client or make a provider call.
            $revision->refresh();
            $decision = $this->eligibility->forRevision($revision);
            if (! $decision->eligible) {
                $this->blocked($work, $leaseToken, $decision->reason ?? 'eligibility_changed', $decision->policyVersion);

                return;
            }
            $provider = $this->providers->forGeneration($generation);
            $embedding = $provider->embedDocument($input);
            $this->resultValidator->assertMatches($embedding, $generation, $input);

            // Keep the final state check and immutable publication in one
            // transaction. Lock source then revision, matching revision
            // lifecycle operations, so withdrawal cannot interleave here.
            $recheck = DB::transaction(function () use ($revision, $chunk, $generation, $embedding): EmbeddingEligibility {
                AutomationKnowledgeSource::withTrashed()
                    ->whereKey($revision->automation_knowledge_source_id)
                    ->lockForUpdate()
                    ->first();
                $lockedRevision = KnowledgeSourceRevision::query()
                    ->whereKey($revision->id)
                    ->lockForUpdate()
                    ->first();
                if (! $lockedRevision) {
                    return EmbeddingEligibility::blocked('unknown', 'missing_source_revision', (string) $generation['eligibility_policy_version']);
                }

                $decision = $this->eligibility->forRevision($lockedRevision);
                if ($decision->eligible) {
                    try {
                        $this->storage->store($chunk, $generation['id'], $generation, $embedding);
                    } catch (EmbeddingGenerationMismatchException) {
                        throw new EmbeddingGenerationMismatchException('An incompatible immutable embedding already exists for this chunk generation.');
                    } catch (Throwable) {
                        throw new EmbeddingStorageException('Embedding storage write failed.');
                    }
                }

                return $decision;
            });
            if (! $recheck->eligible) {
                $this->blocked($work, $leaseToken, $recheck->reason ?? 'eligibility_changed', $recheck->policyVersion);

                return;
            }

            $this->ready($work, $leaseToken, $recheck->policyVersion);
        } catch (EmbeddingGenerationMismatchException) {
            $this->logFailure($work, 'generation_metadata_mismatch');
            $this->blocked($work, $leaseToken, 'generation_metadata_mismatch');
        } catch (EmbeddingStorageException) {
            $this->logFailure($work, 'vector_storage_error');
            $this->blocked($work, $leaseToken, 'vector_storage_error');
        } catch (InvalidArgumentException) {
            $this->logFailure($work, 'invalid_embedding_result');
            $this->terminal($work, $leaseToken, 'invalid_embedding_result');
        } catch (Throwable $exception) {
            $retryable = $this->retryable($work, $leaseToken);
            $providerFailure = $exception instanceof EmbeddingProviderException;
            $this->logFailure(
                $work,
                $retryable ? 'provider_temporary_failure' : 'provider_attempts_exhausted',
                $providerFailure ? 'provider' : 'unexpected',
            );
            if ($retryable) {
                if ($providerFailure) {
                    throw new EmbeddingProviderException('Embedding provider failed; see work item status.');
                }

                throw new RuntimeException('Embedding work failed; see work item status.');
            }
        }
    }

    private function logFailure(KnowledgeEmbeddingWorkItem $work, string $reason, ?string $failureKind = null): void
    {
        $context = [
            'work_item_id' => (int) $work->id,
            'reason' => $reason,
        ];
        if ($failureKind !== null) {
            $context['failure_kind'] = $failureKind;
        }

        try {
            Log::warning('Embedding indexing failed.', $context);
        } catch (Throwable) {
            // A broken log sink must not alter the persisted safe work state or
            // turn optional embedding failure handling into an application error.
        }
    }

    /** @return array{KnowledgeEmbeddingWorkItem, string}|null */
    private function claim(int $workItemId): ?array
    {
        return DB::transaction(function () use ($workItemId): ?array {
            $work = KnowledgeEmbeddingWorkItem::query()->lockForUpdate()->find($workItemId);
            if (! $work || $work->status === KnowledgeEmbeddingWorkItem::READY) {
                return null;
            }
            if (! $this->registry->enabled()) {
                $work->update([
                    'status' => KnowledgeEmbeddingWorkItem::BLOCKED,
                    'safe_reason_code' => 'embedding_disabled',
                    'lease_token' => null,
                    'lease_expires_at' => null,
                ]);

                return null;
            }
            if ($work->status === KnowledgeEmbeddingWorkItem::RUNNING && $work->lease_expires_at?->isFuture()) {
                return null;
            }
            if ($work->next_attempt_at?->isFuture()) {
                return null;
            }

            $token = (string) Str::uuid();
            $work->update([
                'status' => KnowledgeEmbeddingWorkItem::RUNNING,
                'safe_reason_code' => null,
                'attempt_count' => $work->attempt_count + 1,
                'lease_token' => $token,
                'lease_expires_at' => now()->addSeconds(max(30, (int) config('knowledge-embedding.worker.lease_seconds', 300))),
                'next_attempt_at' => null,
                'last_attempt_at' => now(),
                'completed_at' => null,
            ]);

            return [$work->fresh(), $token];
        });
    }

    private function blocked(KnowledgeEmbeddingWorkItem $work, string $token, string $reason, ?string $policyVersion = null): void
    {
        $this->complete($work, $token, KnowledgeEmbeddingWorkItem::BLOCKED, $reason, $policyVersion);
    }

    private function terminal(KnowledgeEmbeddingWorkItem $work, string $token, string $reason): void
    {
        $this->complete($work, $token, KnowledgeEmbeddingWorkItem::TERMINAL_FAILURE, $reason);
    }

    private function ready(KnowledgeEmbeddingWorkItem $work, string $token, string $policyVersion): void
    {
        $this->complete($work, $token, KnowledgeEmbeddingWorkItem::READY, null, $policyVersion);
    }

    private function complete(
        KnowledgeEmbeddingWorkItem $work,
        string $token,
        string $status,
        ?string $reason,
        ?string $policyVersion = null,
    ): void {
        KnowledgeEmbeddingWorkItem::query()
            ->whereKey($work->id)
            ->where('lease_token', $token)
            ->update([
                'status' => $status,
                'safe_reason_code' => $reason,
                'policy_version' => $policyVersion ?? $work->policy_version,
                'lease_token' => null,
                'lease_expires_at' => null,
                'next_attempt_at' => null,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function retryable(KnowledgeEmbeddingWorkItem $work, string $token): bool
    {
        $maxAttempts = max(1, (int) config('knowledge-embedding.worker.max_attempts', 3));
        $terminal = $work->attempt_count >= $maxAttempts;
        KnowledgeEmbeddingWorkItem::query()
            ->whereKey($work->id)
            ->where('lease_token', $token)
            ->update([
                'status' => $terminal ? KnowledgeEmbeddingWorkItem::TERMINAL_FAILURE : KnowledgeEmbeddingWorkItem::RETRYABLE_FAILURE,
                'safe_reason_code' => $terminal ? 'provider_attempts_exhausted' : 'provider_temporary_failure',
                'lease_token' => null,
                'lease_expires_at' => null,
                'next_attempt_at' => $terminal ? null : now()->addSeconds(max(1, (int) config('knowledge-embedding.worker.retry_backoff_seconds', 60))),
                'completed_at' => $terminal ? now() : null,
                'updated_at' => now(),
            ]);

        return ! $terminal;
    }
}
