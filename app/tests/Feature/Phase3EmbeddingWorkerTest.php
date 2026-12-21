<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEmbeddingWorkItem;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\Embedding\ApprovedEmbeddingInput;
use App\Services\Knowledge\Embedding\DeterministicEmbeddingProvider;
use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingIndexingService;
use App\Services\Knowledge\Embedding\EmbeddingProviderException;
use App\Services\Knowledge\Embedding\EmbeddingProviderInterface;
use App\Services\Knowledge\Embedding\EmbeddingScheduler;
use App\Services\Knowledge\Embedding\EmbeddingVector;
use App\Services\Knowledge\Embedding\SemanticRetriever;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageException;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use App\Services\Knowledge\Embedding\Storage\InMemoryEmbeddingStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class Phase3EmbeddingWorkerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(EmbeddingStorageInterface::class, new InMemoryEmbeddingStorage);
        config()->set('knowledge-embedding.rollout_scopes', 'global');
    }

    public function test_dry_run_makes_no_writes_and_backfill_is_idempotent_and_resumable(): void
    {
        $source = $this->eligibleSource();
        $chunk = $source->currentRevision->chunks()->firstOrFail();

        $this->assertSame(0, Artisan::call('automation-knowledge:rebuild-embeddings', ['--dry-run' => true, '--limit' => 1]));
        $this->assertDatabaseCount('knowledge_embedding_work_items', 0);
        $dryRun = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $dryRun['eligible']);
        $this->assertSame(0, $dryRun['successful']);
        $this->assertTrue($dryRun['dry_run']);

        config()->set('knowledge-embedding.enabled', true);
        $this->assertSame(0, Artisan::call('automation-knowledge:rebuild-embeddings', ['--limit' => 1, '--batch' => 1]));
        $backfill = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $backfill['successful']);
        $this->assertSame(0, $backfill['failed']);
        $this->assertSame(0, $backfill['outstanding']);
        $work = KnowledgeEmbeddingWorkItem::firstOrFail();
        $this->assertSame(KnowledgeEmbeddingWorkItem::READY, $work->status);
        $this->assertSame(1, $work->attempt_count);
        $this->assertTrue(app(EmbeddingStorageInterface::class)->has(
            (int) $chunk->id,
            app(EmbeddingGenerationRegistry::class)->get('fixture-v1'),
            hash('sha256', (string) $chunk->content),
        ));

        $this->assertSame(0, Artisan::call('automation-knowledge:rebuild-embeddings', ['--after' => 0, '--limit' => 1]));
        $this->assertDatabaseCount('knowledge_embedding_work_items', 1);
        $this->assertSame(1, $work->fresh()->attempt_count);
    }

    public function test_approval_schedules_chunks_only_after_the_revision_is_approved(): void
    {
        $source = $this->eligibleSource(approved: false);
        $this->assertDatabaseCount('knowledge_embedding_work_items', 0);
        config()->set('knowledge-embedding.enabled', true);

        $source->update([
            'is_approved' => true,
            'approved_by' => $source->created_by,
            'approved_at' => now(),
        ]);

        $this->assertDatabaseHas('knowledge_embedding_work_items', [
            'knowledge_chunk_id' => $source->fresh()->currentRevision->chunks()->firstOrFail()->id,
            'status' => KnowledgeEmbeddingWorkItem::READY,
        ]);
    }

    public function test_a_queued_item_makes_no_provider_call_when_embeddings_are_disabled(): void
    {
        $work = $this->workItem($this->eligibleSource());

        app(EmbeddingIndexingService::class)->process((int) $work->id);

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::BLOCKED, $work->status);
        $this->assertSame('embedding_disabled', $work->safe_reason_code);
        $this->assertSame(0, $work->attempt_count);
    }

    public function test_an_expired_worker_lease_can_be_resumed_without_overwriting_work_history(): void
    {
        $work = $this->workItem($this->eligibleSource());
        $work->update([
            'status' => KnowledgeEmbeddingWorkItem::RUNNING,
            'attempt_count' => 1,
            'lease_token' => str()->uuid(),
            'lease_expires_at' => now()->subMinute(),
        ]);
        config()->set('knowledge-embedding.enabled', true);

        $this->assertTrue(app(EmbeddingScheduler::class)->scheduleChunk($work->chunk));

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::READY, $work->status);
        $this->assertSame(2, $work->attempt_count);
        $this->assertNull($work->lease_token);
    }

    public function test_an_active_lease_prevents_a_second_worker_claim(): void
    {
        $work = $this->workItem($this->eligibleSource());
        $leaseToken = (string) str()->uuid();
        $work->update([
            'status' => KnowledgeEmbeddingWorkItem::RUNNING,
            'attempt_count' => 1,
            'lease_token' => $leaseToken,
            'lease_expires_at' => now()->addMinute(),
        ]);
        config()->set('knowledge-embedding.enabled', true);

        $this->assertFalse(app(EmbeddingScheduler::class)->scheduleChunk($work->chunk));
        app(EmbeddingIndexingService::class)->process((int) $work->id);

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::RUNNING, $work->status);
        $this->assertSame(1, $work->attempt_count);
        $this->assertSame($leaseToken, $work->lease_token);
    }

    public function test_ready_work_can_be_reconciled_and_blocks_generation_identity_drift_without_a_provider_call(): void
    {
        $work = $this->workItem($this->eligibleSource());
        $generation = app(EmbeddingGenerationRegistry::class)->get('fixture-v1');
        config()->set('knowledge-embedding.enabled', true);
        app(EmbeddingIndexingService::class)->process((int) $work->id);
        $this->assertSame(KnowledgeEmbeddingWorkItem::READY, $work->fresh()->status);

        config()->set('knowledge-embedding.generations.fixture-v1.model_revision', 'changed-revision');
        $this->app->bind(EmbeddingProviderInterface::class, fn () => throw new RuntimeException('Provider must not be resolved.'));
        Log::spy();

        $this->assertSame(0, Artisan::call('automation-knowledge:rebuild-embeddings', [
            '--limit' => 1,
            '--reconcile-ready' => true,
        ]));

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::BLOCKED, $work->status);
        $this->assertSame('generation_metadata_mismatch', $work->safe_reason_code);
        $this->assertSame(2, $work->attempt_count);
        $this->assertTrue(app(EmbeddingStorageInterface::class)->has(
            (int) $work->chunk->id,
            $generation,
            hash('sha256', (string) $work->chunk->content),
        ));
        Log::shouldHaveReceived('warning')->once()->with('Embedding indexing failed.', [
            'work_item_id' => (int) $work->id,
            'reason' => 'generation_metadata_mismatch',
        ]);
    }

    public function test_candidate_generation_can_be_backfilled_switched_and_rolled_back_without_mixing_vectors(): void
    {
        $source = $this->eligibleSource();
        $chunk = $source->currentRevision->chunks()->firstOrFail();
        $storage = new class extends InMemoryEmbeddingStorage
        {
            public ?string $lastNearestGenerationId = null;

            public function nearest(
                array $queryVector,
                array $generation,
                ?string $provider,
                ?string $osFamily,
                array $overlayGroupIds,
                int $limit,
            ): array {
                $this->lastNearestGenerationId = $generation['id'];

                return parent::nearest($queryVector, $generation, $provider, $osFamily, $overlayGroupIds, $limit);
            }
        };
        $this->app->instance(EmbeddingStorageInterface::class, $storage);
        $fixtureV1 = config('knowledge-embedding.generations.fixture-v1');
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'knowledge-embedding.generations.fixture-v2' => [
                ...$fixtureV1,
                'model_revision' => 'fixture-v2',
            ],
        ]);

        $this->assertSame(0, Artisan::call('automation-knowledge:rebuild-embeddings', ['--limit' => 1]));
        $this->assertSame(0, Artisan::call('automation-knowledge:rebuild-embeddings', [
            '--generation' => 'fixture-v2',
            '--limit' => 1,
        ]));

        $this->assertDatabaseHas('knowledge_embedding_work_items', [
            'knowledge_chunk_id' => $chunk->id,
            'generation_id' => 'fixture-v1',
            'status' => KnowledgeEmbeddingWorkItem::READY,
        ]);
        $this->assertDatabaseHas('knowledge_embedding_work_items', [
            'knowledge_chunk_id' => $chunk->id,
            'generation_id' => 'fixture-v2',
            'status' => KnowledgeEmbeddingWorkItem::READY,
        ]);
        foreach (['fixture-v1', 'fixture-v2'] as $generationId) {
            $this->assertTrue($storage->has(
                (int) $chunk->id,
                app(EmbeddingGenerationRegistry::class)->get($generationId),
                hash('sha256', (string) $chunk->content),
            ));
        }

        app(SemanticRetriever::class)
            ->retrieve('approved Ubuntu audit logging guidance', null, null, []);
        $this->assertSame('fixture-v1', $storage->lastNearestGenerationId);

        config()->set('knowledge-embedding.active_generation', 'fixture-v2');
        app(SemanticRetriever::class)
            ->retrieve('approved Ubuntu audit logging guidance', null, null, []);
        $this->assertSame('fixture-v2', $storage->lastNearestGenerationId);

        config()->set('knowledge-embedding.active_generation', 'fixture-v1');
        app(SemanticRetriever::class)
            ->retrieve('approved Ubuntu audit logging guidance', null, null, []);
        $this->assertSame('fixture-v1', $storage->lastNearestGenerationId);
    }

    public function test_embedding_indexing_is_limited_to_the_enabled_rbac_scope_and_shared_global_sources(): void
    {
        $roleId = Role::where('name', 'administrator')->firstOrFail()->id;
        $activeGroup = $this->rbacGroup($roleId, 'Active rollout');
        $inactiveGroup = $this->rbacGroup($roleId, 'Inactive rollout');
        $activeSource = $this->eligibleSource(rbacGroupId: (int) $activeGroup->id);
        $inactiveSource = $this->eligibleSource(rbacGroupId: (int) $inactiveGroup->id);
        $globalSource = $this->eligibleSource();
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.rollout_scopes' => (string) $activeGroup->id,
        ]);

        $scheduler = app(EmbeddingScheduler::class);
        $this->assertSame(1, $scheduler->scheduleRevision($activeSource->currentRevision));
        $this->assertSame(0, $scheduler->scheduleRevision($inactiveSource->currentRevision));
        $this->assertSame(1, $scheduler->scheduleRevision($globalSource->currentRevision));

        $this->assertDatabaseHas('knowledge_embedding_work_items', [
            'knowledge_chunk_id' => $activeSource->currentRevision->chunks()->firstOrFail()->id,
            'status' => KnowledgeEmbeddingWorkItem::READY,
        ]);
        $this->assertDatabaseHas('knowledge_embedding_work_items', [
            'knowledge_chunk_id' => $inactiveSource->currentRevision->chunks()->firstOrFail()->id,
            'status' => KnowledgeEmbeddingWorkItem::BLOCKED,
            'safe_reason_code' => 'rollout_scope_not_enabled',
        ]);
        $this->assertDatabaseHas('knowledge_embedding_work_items', [
            'knowledge_chunk_id' => $globalSource->currentRevision->chunks()->firstOrFail()->id,
            'status' => KnowledgeEmbeddingWorkItem::READY,
        ]);
    }

    public function test_queued_work_outside_the_current_scope_is_blocked_before_provider_resolution(): void
    {
        $roleId = Role::where('name', 'administrator')->firstOrFail()->id;
        $group = $this->rbacGroup($roleId, 'Queued rollout');
        $work = $this->workItem($this->eligibleSource(rbacGroupId: (int) $group->id));
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.rollout_scopes' => 'global',
        ]);
        $this->app->bind(
            EmbeddingProviderInterface::class,
            fn () => throw new RuntimeException('Out-of-scope work must not resolve a provider.'),
        );

        app(EmbeddingIndexingService::class)->process((int) $work->id);

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::BLOCKED, $work->status);
        $this->assertSame('rollout_scope_not_enabled', $work->safe_reason_code);
        $this->assertFalse(app(EmbeddingStorageInterface::class)->has(
            (int) $work->knowledge_chunk_id,
            app(EmbeddingGenerationRegistry::class)->get($work->generation_id),
            hash('sha256', (string) $work->chunk->content),
        ));
    }

    public function test_backfill_requires_the_requested_rbac_scope_to_be_enabled(): void
    {
        $roleId = Role::where('name', 'administrator')->firstOrFail()->id;
        $group = $this->rbacGroup($roleId, 'Backfill rollout');
        $source = $this->eligibleSource(rbacGroupId: (int) $group->id);
        config()->set('knowledge-embedding.rollout_scopes', 'global');

        $this->assertSame(1, Artisan::call('automation-knowledge:rebuild-embeddings', [
            '--rbac-group' => $group->id,
            '--dry-run' => true,
        ]));
        $this->assertStringContainsString('requested rollout scope is not enabled', Artisan::output());
        $this->assertDatabaseCount('knowledge_embedding_work_items', 0);

        config()->set('knowledge-embedding.rollout_scopes', '12,invalid');
        $this->assertSame(1, Artisan::call('automation-knowledge:rebuild-embeddings', [
            '--rbac-group' => 12,
            '--dry-run' => true,
        ]));
        $this->assertStringContainsString('Invalid KNOWLEDGE_EMBEDDING_ROLLOUT_SCOPES value', Artisan::output());
        $this->assertDatabaseCount('knowledge_embedding_work_items', 0);

        config()->set('knowledge-embedding.rollout_scopes', (string) $group->id);
        $this->assertSame(0, Artisan::call('automation-knowledge:rebuild-embeddings', [
            '--rbac-group' => $group->id,
            '--dry-run' => true,
            '--limit' => 1,
        ]));
        $dryRun = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $dryRun['eligible']);
        $this->assertSame(0, $dryRun['scheduled']);
        $this->assertSame($source->currentRevision->chunks()->firstOrFail()->id, $dryRun['last_chunk_id']);
        $this->assertDatabaseCount('knowledge_embedding_work_items', 0);
    }

    public function test_in_memory_storage_rejects_conflicting_provider_results(): void
    {
        $chunk = $this->eligibleSource()->currentRevision->chunks()->firstOrFail();
        $generation = app(EmbeddingGenerationRegistry::class)->get('fixture-v1');
        $storage = app(EmbeddingStorageInterface::class);
        $vector = array_fill(0, $generation['dimensions'], 1.0);
        $checksum = hash('sha256', (string) $chunk->content);
        $embedding = new EmbeddingVector($vector, $generation['dimensions'], $generation['model'], $generation['model_revision'], $checksum, $generation['driver']);
        $storage->store($chunk, $generation['id'], $generation, $embedding);

        $conflict = new EmbeddingVector($vector, $generation['dimensions'], $generation['model'], 'changed-revision', $checksum, $generation['driver']);
        $this->expectException(EmbeddingStorageException::class);
        $storage->store($chunk, $generation['id'], $generation, $conflict);
    }

    public function test_missing_vector_storage_blocks_work_without_failing_synchronous_approval(): void
    {
        $source = $this->eligibleSource(approved: false);
        config()->set('knowledge-embedding.enabled', true);
        $this->app->instance(EmbeddingStorageInterface::class, new class implements EmbeddingStorageInterface
        {
            public function available(): bool
            {
                return false;
            }

            public function has(int $chunkId, array $generation, string $inputChecksum): bool
            {
                throw new EmbeddingStorageException('Unavailable storage must not be queried.');
            }

            public function store(
                KnowledgeChunk $chunk,
                string $generationId,
                array $generation,
                EmbeddingVector $embedding,
            ): void {
                throw new EmbeddingStorageException('Unavailable storage must not be written.');
            }

            public function nearest(
                array $queryVector,
                array $generation,
                ?string $provider,
                ?string $osFamily,
                array $overlayGroupIds,
                int $limit,
            ): array {
                throw new EmbeddingStorageException('Unavailable storage must not be searched.');
            }
        });
        $this->app->bind(EmbeddingProviderInterface::class, fn () => throw new \LogicException('Provider must not be resolved.'));

        $source->update([
            'is_approved' => true,
            'approved_by' => $source->created_by,
            'approved_at' => now(),
        ]);

        $work = KnowledgeEmbeddingWorkItem::firstOrFail();
        $this->assertSame(KnowledgeEmbeddingWorkItem::BLOCKED, $work->status);
        $this->assertSame('vector_storage_unavailable', $work->safe_reason_code);
        $this->assertSame(1, $work->attempt_count);
    }

    public function test_a_broken_log_sink_cannot_change_the_worker_failure_state(): void
    {
        $work = $this->workItem($this->eligibleSource());
        config()->set('knowledge-embedding.enabled', true);
        $this->app->instance(EmbeddingStorageInterface::class, new class extends InMemoryEmbeddingStorage
        {
            public function available(): bool
            {
                return false;
            }
        });
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('log sink unavailable'));

        app(EmbeddingIndexingService::class)->process((int) $work->id);

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::BLOCKED, $work->status);
        $this->assertSame('vector_storage_unavailable', $work->safe_reason_code);
        $this->assertSame(1, $work->attempt_count);
    }

    public function test_provider_failures_are_bounded_and_record_only_safe_reason_codes(): void
    {
        $source = $this->eligibleSource();
        $work = $this->workItem($source);
        config()->set('knowledge-embedding.enabled', true);
        config()->set('knowledge-embedding.worker.retry_backoff_seconds', 1);
        config()->set('knowledge-embedding.worker.max_attempts', 2);
        Log::spy();
        $this->app->bind(EmbeddingProviderInterface::class, fn () => new class implements EmbeddingProviderInterface
        {
            public function embedDocument(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                throw new EmbeddingProviderException('sensitive upstream detail: '.$input->text);
            }

            public function embedQuery(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                throw new EmbeddingProviderException('not used');
            }

            public function name(): string
            {
                return 'failing-fixture';
            }
        });

        try {
            app(EmbeddingIndexingService::class)->process((int) $work->id);
            $this->fail('The first provider failure should remain retryable.');
        } catch (EmbeddingProviderException $exception) {
            $this->assertSame('Embedding provider failed; see work item status.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('sensitive upstream detail', (string) $exception);
            $this->assertStringNotContainsString($source->content, (string) $exception);
        }
        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::RETRYABLE_FAILURE, $work->status);
        $this->assertSame('provider_temporary_failure', $work->safe_reason_code);
        $this->assertStringNotContainsString('sensitive', (string) $work->safe_reason_code);

        $work->update(['next_attempt_at' => now()->subSecond()]);
        app(EmbeddingIndexingService::class)->process((int) $work->id);
        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::TERMINAL_FAILURE, $work->status);
        $this->assertSame('provider_attempts_exhausted', $work->safe_reason_code);
        $this->assertSame(2, $work->attempt_count);
        Log::shouldHaveReceived('warning')->with('Embedding indexing failed.', [
            'work_item_id' => (int) $work->id,
            'reason' => 'provider_temporary_failure',
            'failure_kind' => 'provider',
        ])->once();
        Log::shouldHaveReceived('warning')->with('Embedding indexing failed.', [
            'work_item_id' => (int) $work->id,
            'reason' => 'provider_attempts_exhausted',
            'failure_kind' => 'provider',
        ])->once();
        Log::shouldNotHaveReceived('error');

        $this->app->bind(EmbeddingProviderInterface::class, fn () => app(DeterministicEmbeddingProvider::class));
        $this->assertTrue(app(EmbeddingScheduler::class)->scheduleChunk($work->chunk, retryFailures: true));
        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::READY, $work->status);
        $this->assertSame(1, $work->attempt_count);
    }

    public function test_unexpected_provider_exception_is_sanitised_before_retry(): void
    {
        $source = $this->eligibleSource();
        $work = $this->workItem($source);
        config()->set('knowledge-embedding.enabled', true);
        Log::spy();
        $this->app->bind(EmbeddingProviderInterface::class, fn () => new class implements EmbeddingProviderInterface
        {
            public function embedDocument(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                throw new RuntimeException('sensitive unexpected error: '.$input->text);
            }

            public function embedQuery(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                throw new RuntimeException('not used');
            }

            public function name(): string
            {
                return 'failing-fixture';
            }
        });

        try {
            app(EmbeddingIndexingService::class)->process((int) $work->id);
            $this->fail('The failed attempt must remain retryable.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Embedding work failed; see work item status.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('sensitive unexpected error', (string) $exception);
            $this->assertStringNotContainsString($source->content, (string) $exception);
        }

        $this->assertSame(KnowledgeEmbeddingWorkItem::RETRYABLE_FAILURE, $work->fresh()->status);
        Log::shouldHaveReceived('warning')->once()->with('Embedding indexing failed.', [
            'work_item_id' => (int) $work->id,
            'reason' => 'provider_temporary_failure',
            'failure_kind' => 'unexpected',
        ]);
        Log::shouldNotHaveReceived('error');
    }

    public function test_storage_lookup_errors_are_logged_without_upstream_details(): void
    {
        $work = $this->workItem($this->eligibleSource());
        config()->set('knowledge-embedding.enabled', true);
        Log::spy();
        $this->app->instance(EmbeddingStorageInterface::class, new class extends InMemoryEmbeddingStorage
        {
            public function has(int $chunkId, array $generation, string $inputChecksum): bool
            {
                throw new RuntimeException('sensitive storage error');
            }
        });

        app(EmbeddingIndexingService::class)->process((int) $work->id);

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::BLOCKED, $work->status);
        $this->assertSame('vector_storage_error', $work->safe_reason_code);
        Log::shouldHaveReceived('warning')->once()->with('Embedding indexing failed.', [
            'work_item_id' => (int) $work->id,
            'reason' => 'vector_storage_error',
        ]);
        Log::shouldNotHaveReceived('error');
    }

    public function test_invalid_embedding_errors_are_terminal_without_logging_upstream_details(): void
    {
        $work = $this->workItem($this->eligibleSource());
        config()->set('knowledge-embedding.enabled', true);
        Log::spy();
        $this->app->bind(EmbeddingProviderInterface::class, fn () => new class implements EmbeddingProviderInterface
        {
            public function embedDocument(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                throw new InvalidArgumentException('sensitive invalid result: '.$input->text);
            }

            public function embedQuery(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                throw new InvalidArgumentException('not used');
            }

            public function name(): string
            {
                return 'invalid-fixture';
            }
        });

        app(EmbeddingIndexingService::class)->process((int) $work->id);

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::TERMINAL_FAILURE, $work->status);
        $this->assertSame('invalid_embedding_result', $work->safe_reason_code);
        Log::shouldHaveReceived('warning')->once()->with('Embedding indexing failed.', [
            'work_item_id' => (int) $work->id,
            'reason' => 'invalid_embedding_result',
        ]);
        Log::shouldNotHaveReceived('error');
    }

    public function test_withdrawal_during_generation_prevents_vector_commit(): void
    {
        $source = $this->eligibleSource();
        $work = $this->workItem($source);
        config()->set('knowledge-embedding.enabled', true);
        $delegate = app(DeterministicEmbeddingProvider::class);
        $this->app->bind(EmbeddingProviderInterface::class, fn () => new class($source, $delegate) implements EmbeddingProviderInterface
        {
            public function __construct(
                private readonly AutomationKnowledgeSource $source,
                private readonly DeterministicEmbeddingProvider $delegate,
            ) {}

            public function embedDocument(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                $this->source->update(['is_approved' => false, 'approved_by' => null, 'approved_at' => null]);

                return $this->delegate->embedDocument($input);
            }

            public function embedQuery(ApprovedEmbeddingInput $input): EmbeddingVector
            {
                return $this->delegate->embedQuery($input);
            }

            public function name(): string
            {
                return 'withdrawal-fixture';
            }
        });

        app(EmbeddingIndexingService::class)->process((int) $work->id);

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::BLOCKED, $work->status);
        $this->assertSame('not_approved', $work->safe_reason_code);
        $this->assertFalse(app(EmbeddingStorageInterface::class)->has(
            (int) $work->knowledge_chunk_id,
            app(EmbeddingGenerationRegistry::class)->get($work->generation_id),
            hash('sha256', (string) $work->chunk->content),
        ));
    }

    public function test_live_ollama_worker_indexes_an_eligible_synthetic_chunk(): void
    {
        if (getenv('KNOWLEDGE_OLLAMA_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set KNOWLEDGE_OLLAMA_INTEGRATION=1 to test the isolated local model.');
        }

        $source = $this->eligibleSource();
        $chunk = $source->currentRevision->chunks()->firstOrFail();
        $work = KnowledgeEmbeddingWorkItem::create([
            'knowledge_chunk_id' => $chunk->id,
            'generation_id' => 'nomic-embed-text-v1.5-0a109f42',
            'status' => KnowledgeEmbeddingWorkItem::PENDING,
            'policy_version' => '1.0.0',
        ]);
        config([
            'knowledge-embedding.active_generation' => $work->generation_id,
            'knowledge-embedding.enabled' => true,
        ]);

        app(EmbeddingIndexingService::class)->process((int) $work->id);

        $this->assertSame(KnowledgeEmbeddingWorkItem::READY, $work->fresh()->status);
        $this->assertTrue(app(EmbeddingStorageInterface::class)->has(
            (int) $chunk->id,
            app(EmbeddingGenerationRegistry::class)->get($work->generation_id),
            hash('sha256', 'search_document: '.$chunk->content),
        ));
    }

    private function eligibleSource(bool $approved = true, ?int $rbacGroupId = null): AutomationKnowledgeSource
    {
        config()->set('knowledge-embedding.enabled', false);
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
        $content = 'Use approved Ubuntu audit logging guidance with bounded and independently verified configuration.';

        return AutomationKnowledgeSource::create([
            'title' => 'Synthetic embedding standard '.str()->random(5),
            'slug' => 'synthetic-embedding-'.str()->random(8),
            'category' => 'Test standard',
            'source_type' => 'manual_standard',
            'rbac_group_id' => $rbacGroupId,
            'data_classification' => 'public',
            'policy_authority' => 'advisory',
            'tags' => ['ubuntu', 'audit'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => $approved,
            'created_by' => $admin->id,
            'approved_by' => $approved ? $admin->id : null,
            'approved_at' => $approved ? now() : null,
        ]);
    }

    private function workItem(AutomationKnowledgeSource $source): KnowledgeEmbeddingWorkItem
    {
        return KnowledgeEmbeddingWorkItem::create([
            'knowledge_chunk_id' => $source->currentRevision->chunks()->firstOrFail()->id,
            'generation_id' => 'fixture-v1',
            'status' => KnowledgeEmbeddingWorkItem::PENDING,
            'policy_version' => '1.0.0',
        ]);
    }

    private function rbacGroup(int $roleId, string $name): RbacGroup
    {
        return RbacGroup::create([
            'name' => $name,
            'slug' => str($name)->slug().'-'.str()->random(6),
            'role_id' => $roleId,
            'is_active' => true,
        ]);
    }
}
