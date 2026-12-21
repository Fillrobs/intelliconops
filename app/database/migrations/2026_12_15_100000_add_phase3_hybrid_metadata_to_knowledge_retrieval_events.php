<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_retrieval_events', function (Blueprint $table): void {
            $table->string('requested_mode', 32)->nullable()->after('retriever_version');
            $table->string('effective_mode', 32)->nullable()->after('requested_mode');
            $table->string('fallback_reason', 64)->nullable()->after('effective_mode');
            $table->string('embedding_generation_id', 96)->nullable()->after('fallback_reason');
            $table->jsonb('retrieval_metadata')->nullable()->after('embedding_generation_id');
            $table->index(['effective_mode', 'created_at'], 'knowledge_retrieval_effective_mode_time_index');
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_retrieval_events', function (Blueprint $table): void {
            $table->dropIndex('knowledge_retrieval_effective_mode_time_index');
            $table->dropColumn([
                'requested_mode', 'effective_mode', 'fallback_reason',
                'embedding_generation_id', 'retrieval_metadata',
            ]);
        });
    }
};
