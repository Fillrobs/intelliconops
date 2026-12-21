<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeEmbeddingWorkItem;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\Embedding\EmbeddingEligibilityService;
use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingIndexingService;
use App\Services\Knowledge\Embedding\EmbeddingProviderInterface;
use App\Services\Knowledge\Embedding\EmbeddingVector;
use App\Services\Knowledge\Embedding\SemanticRetriever;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageException;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Phase3PgvectorStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_pgvector_storage_round_trip_is_dimension_checked_and_idempotent(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Real pgvector storage is exercised by the isolated PostgreSQL suite.');
        }
        $available = DB::selectOne("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'");
        if (! $available) {
            $this->markTestSkipped('The selected PostgreSQL test image does not provide pgvector.');
        }

        config()->set('knowledge-embedding.rollout_scopes', 'global');
        $this->assertSame(0, Artisan::call('automation-knowledge:provision-vector-storage', ['--install-extension' => true]));
        $storage = app(EmbeddingStorageInterface::class);
        $this->assertTrue($storage->available());

        $admin = User::factory()->create(['role_id' => Role::where('name', 'administrator')->firstOrFail()->id]);
        $restrictedContent = 'Synthetic confidential content that must not enter semantic results.';
        $restrictedSource = AutomationKnowledgeSource::create([
            'title' => 'Pgvector restricted candidate',
            'slug' => 'pgvector-restricted-'.str()->random(6),
            'category' => 'Test standard',
            'data_classification' => 'confidential',
            'policy_authority' => 'advisory',
            'content' => $restrictedContent,
            'checksum' => hash('sha256', $restrictedContent),
            'is_approved' => true,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);
        $overlayGroup = RbacGroup::create([
            'name' => 'Pgvector test overlay',
            'slug' => 'pgvector-test-overlay-'.str()->random(6),
            'role_id' => $admin->role_id,
            'is_active' => true,
        ]);
        $overlayContent = 'Synthetic approved overlay guidance for semantic filtering.';
        $overlaySource = AutomationKnowledgeSource::create([
            'title' => 'Pgvector overlay candidate',
            'slug' => 'pgvector-overlay-'.str()->random(6),
            'category' => 'Test standard',
            'data_classification' => 'public',
            'policy_authority' => 'advisory',
            'rbac_group_id' => $overlayGroup->id,
            'content' => $overlayContent,
            'checksum' => hash('sha256', $overlayContent),
            'is_approved' => true,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);
        $content = 'Synthetic approved content for the isolated pgvector round trip.';
        $source = AutomationKnowledgeSource::create([
            'title' => 'Pgvector round trip',
            'slug' => 'pgvector-round-trip-'.str()->random(6),
            'category' => 'Test standard',
            'data_classification' => 'public',
            'policy_authority' => 'advisory',
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);
        $chunk = $source->currentRevision->chunks()->firstOrFail();
        $input = app(EmbeddingEligibilityService::class)->approvedDocumentInput($source->currentRevision, $chunk->content);
        $embedding = app(EmbeddingProviderInterface::class)->embedDocument($input);
        $generation = app(EmbeddingGenerationRegistry::class)->active();

        $storage->store($chunk, $generation['id'], $generation, $embedding);
        $storage->store(
            $restrictedSource->currentRevision->chunks()->firstOrFail(),
            $generation['id'],
            $generation,
            $embedding,
        );
        $storage->store(
            $overlaySource->currentRevision->chunks()->firstOrFail(),
            $generation['id'],
            $generation,
            $embedding,
        );
        $storage->store($chunk, $generation['id'], $generation, $embedding);

        $this->assertTrue($storage->has((int) $chunk->id, $generation, $input->checksum));
        $this->assertSame(3, DB::table('knowledge_embeddings')->count());
        $row = DB::selectOne('SELECT dimensions, vector_dims(vector) AS actual_dimensions, vector <=> vector AS self_distance FROM knowledge_embeddings LIMIT 1');
        $this->assertSame(768, (int) $row->dimensions);
        $this->assertSame(768, (int) $row->actual_dimensions);
        $this->assertEqualsWithDelta(0.0, (float) $row->self_distance, 0.000001);
        $nearest = $storage->nearest($embedding->vector, $generation, null, null, [], 1);
        $this->assertCount(1, $nearest);
        $this->assertSame((int) $chunk->id, (int) $nearest[0]['chunk']->id);

        try {
            $storage->has((int) $chunk->id, [...$generation, 'model_revision' => 'changed-revision'], $input->checksum);
            $this->fail('A vector from a different generation identity must not be reused.');
        } catch (EmbeddingStorageException $exception) {
            $this->assertSame('An incompatible immutable embedding already exists for this chunk generation.', $exception->getMessage());
        }
        $this->assertEqualsWithDelta(0.0, $nearest[0]['distance'], 0.000001);
        $withOverlay = $storage->nearest($embedding->vector, $generation, null, null, [(int) $overlayGroup->id], 5);
        $this->assertCount(2, $withOverlay);
        $this->assertContains(
            (int) $overlaySource->currentRevision->chunks()->firstOrFail()->id,
            array_map(fn (array $candidate): int => (int) $candidate['chunk']->id, $withOverlay),
        );

        $otherGeneration = [...$generation, 'id' => 'fixture-other-v2', 'dimensions' => 2];
        $otherEmbedding = new EmbeddingVector(
            vector: [1.0, 0.0],
            dimensions: 2,
            model: $generation['model'],
            modelRevision: $generation['model_revision'],
            inputChecksum: $input->checksum,
            provider: $generation['driver'],
        );
        $storage->store($chunk, $otherGeneration['id'], $otherGeneration, $otherEmbedding);

        $nearest = $storage->nearest($embedding->vector, $generation, null, null, [], 1);
        $this->assertCount(1, $nearest);
        $this->assertSame((int) $chunk->id, (int) $nearest[0]['chunk']->id);
    }

    public function test_live_ollama_worker_and_postgres_retrieve_an_eligible_synthetic_chunk(): void
    {
        if (getenv('KNOWLEDGE_OLLAMA_INTEGRATION') !== '1' || DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires opt-in Ollama and an isolated PostgreSQL/pgvector database.');
        }

        $this->assertSame(0, Artisan::call('automation-knowledge:provision-vector-storage', ['--install-extension' => true]));
        $admin = User::factory()->create(['role_id' => Role::where('name', 'administrator')->firstOrFail()->id]);
        $content = 'Synthetic Ubuntu guidance: retain operating system audit logs for incident investigation.';
        $source = AutomationKnowledgeSource::create([
            'title' => 'Synthetic Ollama and pgvector integration',
            'slug' => 'ollama-pgvector-'.str()->random(6),
            'category' => 'Test standard',
            'data_classification' => 'public',
            'policy_authority' => 'advisory',
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);
        $chunk = $source->currentRevision->chunks()->firstOrFail();
        $generationId = 'nomic-embed-text-v1.5-0a109f42';
        $work = KnowledgeEmbeddingWorkItem::create([
            'knowledge_chunk_id' => $chunk->id,
            'generation_id' => $generationId,
            'status' => KnowledgeEmbeddingWorkItem::PENDING,
            'policy_version' => '1.0.0',
        ]);
        config([
            'knowledge-embedding.active_generation' => $generationId,
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'knowledge-embedding.rollout_scopes' => 'global',
        ]);

        app(EmbeddingIndexingService::class)->process((int) $work->id);

        $this->assertSame(KnowledgeEmbeddingWorkItem::READY, $work->fresh()->status);
        $this->assertDatabaseHas('knowledge_embeddings', [
            'knowledge_chunk_id' => $chunk->id,
            'generation_id' => $generationId,
            'dimensions' => 768,
            'input_checksum' => hash('sha256', 'search_document: '.$chunk->content),
        ]);
        $result = app(SemanticRetriever::class)->retrieve('How can operating system activity be investigated?', null, null, []);
        $this->assertNull($result->fallbackReason);
        $this->assertSame(
            [(int) $chunk->id],
            array_map(fn (array $candidate): int => (int) $candidate['chunk']->id, $result->candidates),
        );

        $source->update(['is_approved' => false, 'approved_by' => null, 'approved_at' => null]);
        $afterWithdrawal = app(SemanticRetriever::class)->retrieve('How can operating system activity be investigated?', null, null, []);
        $this->assertSame('no_semantic_matches', $afterWithdrawal->fallbackReason);
        $this->assertSame([], $afterWithdrawal->candidates);
        $this->assertDatabaseHas('knowledge_embeddings', ['knowledge_chunk_id' => $chunk->id, 'generation_id' => $generationId]);
    }
}
