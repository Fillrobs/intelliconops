<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProvisionKnowledgeVectorStorage extends Command
{
    protected $signature = 'automation-knowledge:provision-vector-storage
        {--install-extension : Install the vector extension when it is available but not installed}
        {--tablespace= : Existing PostgreSQL tablespace for the vector relation}
        {--dry-run : Validate prerequisites and print the intended action without changing the database}';

    protected $description = 'Explicitly provision the optional PostgreSQL pgvector relation for Automation Knowledge';

    public function handle(): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->error('Vector storage provisioning requires PostgreSQL. Lexical-only migrations remain portable.');

            return self::FAILURE;
        }

        $available = DB::selectOne("SELECT default_version, installed_version FROM pg_available_extensions WHERE name = 'vector'");
        if (! $available) {
            $this->error('The PostgreSQL server does not provide the vector extension. Use the approved pgvector image first.');

            return self::FAILURE;
        }

        $tablespace = $this->tablespace();
        if ($tablespace === false) {
            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->info('Prerequisites passed. Would '.($available->installed_version ? 'reuse' : 'install').' vector extension and provision knowledge_embeddings'.($tablespace ? " in tablespace {$tablespace}" : '').'.');

            return self::SUCCESS;
        }
        if (! $available->installed_version && ! $this->option('install-extension')) {
            $this->error('The vector extension is available but not installed. Re-run with --install-extension after backup/rollback approval.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($available, $tablespace): void {
                if (! $available->installed_version) {
                    DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
                }
                $tablespaceSql = $tablespace ? ' TABLESPACE "'.str_replace('"', '""', $tablespace).'"' : '';
                DB::statement(<<<SQL
                    CREATE TABLE IF NOT EXISTS knowledge_embeddings (
                        id bigserial PRIMARY KEY,
                        knowledge_chunk_id bigint NOT NULL REFERENCES knowledge_chunks(id) ON DELETE RESTRICT,
                        generation_id varchar(128) NOT NULL,
                        provider varchar(64) NOT NULL,
                        model varchar(160) NOT NULL,
                        model_revision varchar(255) NOT NULL,
                        dimensions integer NOT NULL CHECK (dimensions > 0),
                        preprocessing_profile varchar(160) NOT NULL,
                        eligibility_policy_version varchar(64) NOT NULL,
                        input_checksum char(64) NOT NULL,
                        vector vector NOT NULL,
                        generated_at timestamptz NOT NULL,
                        created_at timestamptz NOT NULL,
                        updated_at timestamptz NOT NULL,
                        CONSTRAINT knowledge_embeddings_chunk_generation_unique UNIQUE (knowledge_chunk_id, generation_id),
                        CONSTRAINT knowledge_embeddings_dimensions_match CHECK (vector_dims(vector) = dimensions),
                        CONSTRAINT knowledge_embeddings_non_zero CHECK (vector_norm(vector) > 0)
                    ){$tablespaceSql}
                    SQL);
                DB::statement('CREATE INDEX IF NOT EXISTS knowledge_embeddings_generation_chunk_index ON knowledge_embeddings (generation_id, knowledge_chunk_id)');
                DB::statement('CREATE INDEX IF NOT EXISTS knowledge_embeddings_checksum_index ON knowledge_embeddings (input_checksum)');
            });
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Vector storage provisioning failed. No content or credentials were written to the command output.');

            return self::FAILURE;
        }

        $version = DB::selectOne("SELECT extversion FROM pg_extension WHERE extname = 'vector'")?->extversion;
        $this->info("knowledge_embeddings is ready with vector {$version}.");

        return self::SUCCESS;
    }

    private function tablespace(): string|false|null
    {
        $tablespace = trim((string) ($this->option('tablespace') ?: config('knowledge-embedding.storage.tablespace', '')));
        if ($tablespace === '') {
            return null;
        }
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,62}$/', $tablespace) !== 1) {
            $this->error('The tablespace name must be a simple PostgreSQL identifier.');

            return false;
        }
        if (! DB::selectOne('SELECT 1 FROM pg_tablespace WHERE spcname = ?', [$tablespace])) {
            $this->error("PostgreSQL tablespace [{$tablespace}] does not exist.");

            return false;
        }

        return $tablespace;
    }
}
