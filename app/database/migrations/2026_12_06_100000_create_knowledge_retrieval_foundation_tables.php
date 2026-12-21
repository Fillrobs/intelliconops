<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_source_revision_id')
                ->constrained('knowledge_source_revisions')
                ->restrictOnDelete();
            $table->foreignId('rbac_group_id')->nullable()->constrained('rbac_groups')->restrictOnDelete();
            $table->string('chunker_version', 32);
            $table->unsignedInteger('ordinal');
            $table->jsonb('heading_path')->nullable();
            $table->text('content');
            $table->unsignedInteger('token_count');
            $table->string('checksum', 64);
            $table->text('search_text');
            $table->timestamps();

            $table->unique(
                ['knowledge_source_revision_id', 'chunker_version', 'ordinal'],
                'knowledge_chunk_revision_version_ordinal_unique',
            );
            $table->index(
                ['rbac_group_id', 'knowledge_source_revision_id'],
                'knowledge_chunk_scope_revision_index',
            );
            $table->index(['checksum', 'chunker_version'], 'knowledge_chunk_checksum_version_index');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE knowledge_chunks
                ADD COLUMN search_vector tsvector
                GENERATED ALWAYS AS (to_tsvector('english', coalesce(search_text, ''))) STORED
                SQL);
            DB::statement('CREATE INDEX knowledge_chunks_search_vector_gin ON knowledge_chunks USING GIN (search_vector)');
        } else {
            Schema::table('knowledge_chunks', function (Blueprint $table) {
                // Test and development databases without PostgreSQL retain the
                // same logical column. Production search uses the tsvector above.
                $table->text('search_vector')->nullable();
            });
        }

        Schema::create('knowledge_retrieval_events', function (Blueprint $table) {
            $table->id();
            $table->string('query_hash', 64);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('rbac_group_id')->nullable()->constrained('rbac_groups')->nullOnDelete();
            $table->foreignId('target_vm_group_id')->nullable()->constrained('vm_groups')->nullOnDelete();
            $table->string('provider', 32)->nullable();
            $table->string('os_family', 32)->nullable();
            $table->string('intent', 96)->nullable();
            $table->jsonb('resolved_scope')->nullable();
            $table->string('retriever_version', 32);
            $table->string('ontology_version', 32);
            $table->unsignedInteger('candidate_count')->default(0);
            $table->unsignedInteger('selected_count')->default(0);
            $table->jsonb('candidate_trace')->nullable();
            $table->jsonb('selected_chunks')->nullable();
            $table->decimal('latency_ms', 12, 3)->nullable();
            $table->string('context_checksum', 64)->nullable();
            $table->string('status', 32)->default('completed');
            $table->timestamps();

            $table->index(['query_hash', 'created_at'], 'knowledge_retrieval_query_time_index');
            $table->index(['user_id', 'created_at'], 'knowledge_retrieval_user_time_index');
            $table->index(['status', 'created_at'], 'knowledge_retrieval_status_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_retrieval_events');
        Schema::dropIfExists('knowledge_chunks');
    }
};
