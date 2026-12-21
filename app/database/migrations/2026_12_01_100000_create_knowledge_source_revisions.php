<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_knowledge_sources', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::create('knowledge_source_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_knowledge_source_id')
                ->constrained('automation_knowledge_sources')
                ->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('state', 32)->index();
            $table->string('source_type', 32)->default('manual');
            $table->string('title');
            $table->string('category', 64);
            $table->string('provider', 32)->nullable();
            $table->string('os_family', 32)->nullable();
            $table->jsonb('tags')->nullable();
            $table->text('content');
            $table->string('checksum', 64);
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('rbac_group_id')->nullable()->constrained('rbac_groups')->restrictOnDelete();
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('knowledge_source_revisions')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['automation_knowledge_source_id', 'revision'],
                'knowledge_source_revision_number_unique',
            );
            $table->index(
                ['state', 'rbac_group_id', 'provider', 'os_family'],
                'knowledge_revision_retrieval_scope_index',
            );
            $table->index(['checksum', 'state'], 'knowledge_revision_checksum_state_index');
        });

        Schema::table('automation_knowledge_sources', function (Blueprint $table) {
            $table->foreignId('current_revision_id')
                ->nullable()
                ->after('approved_at')
                ->constrained('knowledge_source_revisions')
                ->nullOnDelete();
        });

        DB::table('automation_knowledge_sources')
            ->orderBy('id')
            ->eachById(function (object $source): void {
                $approved = (bool) $source->is_approved;
                $revisionId = DB::table('knowledge_source_revisions')->insertGetId([
                    'automation_knowledge_source_id' => $source->id,
                    'revision' => 1,
                    'state' => $approved ? 'approved' : 'review_required',
                    'source_type' => 'manual',
                    'title' => $source->title,
                    'category' => $source->category,
                    'provider' => $source->provider,
                    'os_family' => $source->os_family,
                    'tags' => $source->tags,
                    'content' => $source->content,
                    'checksum' => $source->checksum,
                    'owner_user_id' => $source->created_by,
                    'rbac_group_id' => null,
                    'valid_from' => $approved ? $source->approved_at : null,
                    'valid_until' => null,
                    'created_by' => $source->created_by,
                    'approved_by' => $source->approved_by,
                    'approved_at' => $source->approved_at,
                    'withdrawn_at' => null,
                    'superseded_by_id' => null,
                    'created_at' => $source->created_at,
                    'updated_at' => $source->updated_at,
                ]);

                DB::table('automation_knowledge_sources')
                    ->where('id', $source->id)
                    ->update(['current_revision_id' => $revisionId]);
            });
    }

    public function down(): void
    {
        Schema::table('automation_knowledge_sources', function (Blueprint $table) {
            $table->dropConstrainedForeignId('current_revision_id');
        });

        Schema::dropIfExists('knowledge_source_revisions');

        Schema::table('automation_knowledge_sources', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
