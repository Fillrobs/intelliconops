<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_embedding_work_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_chunk_id')->constrained('knowledge_chunks')->restrictOnDelete();
            $table->string('generation_id', 128);
            $table->string('status', 32)->default('pending');
            $table->string('policy_version', 64)->nullable();
            $table->string('safe_reason_code', 64)->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['knowledge_chunk_id', 'generation_id'], 'knowledge_embedding_work_chunk_generation_unique');
            $table->index(['status', 'next_attempt_at', 'id'], 'knowledge_embedding_work_retry_index');
            $table->index(['generation_id', 'status'], 'knowledge_embedding_work_generation_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_embedding_work_items');
    }
};
