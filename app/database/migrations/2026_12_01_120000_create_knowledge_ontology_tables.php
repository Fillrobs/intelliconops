<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Align the legacy column default with the controlled source types
        // introduced by the governance migration.
        Schema::table('knowledge_source_revisions', function (Blueprint $table) {
            $table->string('source_type', 32)->default('manual_standard')->change();
        });

        Schema::create('knowledge_concepts', function (Blueprint $table) {
            $table->id();
            $table->string('key', 160)->unique();
            $table->string('concept_type', 48);
            $table->string('label', 160);
            $table->text('description')->nullable();
            $table->string('state', 24)->index();
            $table->string('origin', 24)->default('manual');
            $table->string('origin_version', 64)->nullable();
            $table->string('ontology_version', 32);
            $table->foreignId('rbac_group_id')->nullable()->constrained('rbac_groups')->restrictOnDelete();
            $table->foreignId('source_revision_id')->nullable()->constrained('knowledge_source_revisions')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('deprecated_at')->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('knowledge_concepts')->nullOnDelete();
            $table->timestamps();

            $table->index(['state', 'concept_type'], 'knowledge_concept_state_type_index');
        });

        Schema::create('knowledge_concept_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_concept_id')->constrained('knowledge_concepts')->cascadeOnDelete();
            $table->string('alias', 160);
            $table->string('normalized_alias', 160)->index();
            $table->string('locale', 16)->nullable();
            $table->string('source', 48)->nullable();
            $table->timestamps();

            $table->unique(['knowledge_concept_id', 'normalized_alias'], 'knowledge_concept_alias_unique');
        });

        Schema::create('knowledge_assertions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_concept_id')->constrained('knowledge_concepts')->restrictOnDelete();
            $table->string('predicate', 32);
            $table->foreignId('object_concept_id')->nullable()->constrained('knowledge_concepts')->restrictOnDelete();
            $table->text('object_literal')->nullable();
            $table->string('state', 24)->index();
            $table->string('origin', 24)->default('manual');
            $table->string('origin_version', 64)->nullable();
            $table->string('ontology_version', 32);
            $table->decimal('confidence', 4, 3)->nullable();
            $table->foreignId('source_revision_id')->nullable()->constrained('knowledge_source_revisions')->restrictOnDelete();
            $table->foreignId('rbac_group_id')->nullable()->constrained('rbac_groups')->restrictOnDelete();
            $table->string('checksum', 64)->index();
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('knowledge_assertions')->nullOnDelete();
            $table->timestamps();

            $table->index(['subject_concept_id', 'predicate'], 'knowledge_assertion_subject_index');
            $table->index(['object_concept_id', 'predicate'], 'knowledge_assertion_object_index');
            $table->index(['state', 'rbac_group_id'], 'knowledge_assertion_scope_index');
        });

        // Approved concept-to-concept adjacency projection for bounded traversal.
        Schema::create('knowledge_edges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_assertion_id')->constrained('knowledge_assertions')->restrictOnDelete();
            $table->foreignId('subject_concept_id')->constrained('knowledge_concepts')->restrictOnDelete();
            $table->string('predicate', 32);
            $table->foreignId('object_concept_id')->constrained('knowledge_concepts')->restrictOnDelete();
            $table->foreignId('rbac_group_id')->nullable()->constrained('rbac_groups')->restrictOnDelete();
            $table->timestamps();

            $table->unique('knowledge_assertion_id', 'knowledge_edge_assertion_unique');
            $table->index(['subject_concept_id', 'predicate'], 'knowledge_edge_subject_index');
            $table->index(['object_concept_id', 'predicate'], 'knowledge_edge_object_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_edges');
        Schema::dropIfExists('knowledge_assertions');
        Schema::dropIfExists('knowledge_concept_aliases');
        Schema::dropIfExists('knowledge_concepts');

        Schema::table('knowledge_source_revisions', function (Blueprint $table) {
            $table->string('source_type', 32)->default('manual')->change();
        });
    }
};
