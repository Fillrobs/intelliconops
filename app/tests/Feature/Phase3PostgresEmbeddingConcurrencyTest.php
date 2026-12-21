<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeEmbeddingWorkItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

trait PostgresDatabaseMigrations
{
    public function setUpPostgresDatabaseMigrations(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP TABLE IF EXISTS public.knowledge_embeddings');
        Artisan::call('migrate:fresh');
        $this->beforeApplicationDestroyed(function (): void {
            DB::statement('DROP TABLE IF EXISTS public.knowledge_embeddings');
            Artisan::call('migrate:rollback');
            RefreshDatabaseState::$migrated = false;
        });
    }
}

class Phase3PostgresEmbeddingConcurrencyTest extends TestCase
{
    use PostgresDatabaseMigrations;

    public function test_two_workers_claim_one_work_item_once_and_store_one_vector(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Concurrent worker claims are exercised by the PostgreSQL CI suite.');
        }
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('The PostgreSQL concurrency test requires proc_open.');
        }

        config()->set('knowledge-embedding.enabled', false);
        config()->set('knowledge-embedding.rollout_scopes', 'global');
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
        $content = 'Synthetic approved guidance for a concurrent embedding worker test.';
        $source = AutomationKnowledgeSource::create([
            'title' => 'Concurrent embedding worker test',
            'slug' => 'concurrent-embedding-'.str()->random(8),
            'category' => 'Test standard',
            'source_type' => 'manual_standard',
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
        $work = KnowledgeEmbeddingWorkItem::create([
            'knowledge_chunk_id' => $chunk->id,
            'generation_id' => 'fixture-v1',
            'status' => KnowledgeEmbeddingWorkItem::PENDING,
            'policy_version' => '1.0.0',
        ]);
        $this->assertSame(0, Artisan::call('automation-knowledge:provision-vector-storage', ['--install-extension' => true]));
        config()->set('knowledge-embedding.enabled', true);

        $workerOne = $this->startWorker((int) $work->id);
        $workerTwo = $this->startWorker((int) $work->id);

        $this->assertWorkerSucceeded($workerOne);
        $this->assertWorkerSucceeded($workerTwo);

        $work->refresh();
        $this->assertSame(KnowledgeEmbeddingWorkItem::READY, $work->status);
        $this->assertSame(1, $work->attempt_count);
        $this->assertNull($work->lease_token);
        $this->assertSame(1, DB::table('knowledge_embeddings')
            ->where('knowledge_chunk_id', $chunk->id)
            ->where('generation_id', 'fixture-v1')
            ->count());
    }

    /** @return array{0: resource, 1: array<int, resource>} */
    private function startWorker(int $workItemId): array
    {
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('knowledge-embedding.enabled', true);
            config()->set('knowledge-embedding.rollout_scopes', 'global');
            $delegate = $app->make(App\Services\Knowledge\Embedding\DeterministicEmbeddingProvider::class);
            $app->instance(App\Services\Knowledge\Embedding\EmbeddingProviderInterface::class, new class($delegate) implements App\Services\Knowledge\Embedding\EmbeddingProviderInterface {
                public function __construct(private readonly App\Services\Knowledge\Embedding\DeterministicEmbeddingProvider $delegate) {}
                public function embedDocument(App\Services\Knowledge\Embedding\ApprovedEmbeddingInput $input): App\Services\Knowledge\Embedding\EmbeddingVector {
                    usleep(500000);
                    return $this->delegate->embedDocument($input);
                }
                public function embedQuery(App\Services\Knowledge\Embedding\ApprovedEmbeddingInput $input): App\Services\Knowledge\Embedding\EmbeddingVector {
                    return $this->delegate->embedQuery($input);
                }
                public function name(): string {
                    return $this->delegate->name();
                }
            });
            $app->make(App\Services\Knowledge\Embedding\EmbeddingIndexingService::class)->process((int) $argv[1]);
            PHP;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $environment = array_replace(getenv() ?: [], [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) config('database.connections.pgsql.host'),
            'DB_PORT' => (string) config('database.connections.pgsql.port'),
            'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
            'DB_USERNAME' => (string) config('database.connections.pgsql.username'),
            'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
            'DB_URL' => '',
            'QUEUE_CONNECTION' => 'sync',
        ]);

        $process = proc_open(
            [PHP_BINARY, '-r', $script, (string) $workItemId],
            $descriptors,
            $pipes,
            base_path(),
            $environment,
        );
        $this->assertIsResource($process, 'Failed to start an embedding worker process.');
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    /** @param array{0: resource, 1: array<int, resource>} $worker */
    private function assertWorkerSucceeded(array $worker): void
    {
        [$process, $pipes] = $worker;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), trim($stdout."\n".$stderr));
    }
}
