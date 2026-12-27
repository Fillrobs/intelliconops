<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprints', function (Blueprint $table) {
            $table->boolean('governance_required')->default(false);
            $table->jsonb('draft_contributors')->nullable();
        });

        Schema::create('blueprint_change_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blueprint_id')->constrained()->restrictOnDelete();
            $table->foreignId('validation_run_id')->constrained('blueprint_validation_runs')->restrictOnDelete();
            $table->string('version');
            $table->unsignedBigInteger('revision');
            $table->string('bundle_checksum', 64);
            $table->jsonb('source_bundle');
            $table->jsonb('base_source')->nullable();
            $table->jsonb('contributor_ids');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 24)->index();
            $table->timestamps();
            $table->index(['blueprint_id', 'status']);
        });

        Schema::create('blueprint_change_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blueprint_change_review_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('actor_snapshot');
            $table->string('decision', 24);
            $table->text('comment')->nullable();
            $table->timestamps();
        });

        Schema::table('blueprint_versions', function (Blueprint $table) {
            $table->foreignId('approved_review_id')->nullable()->unique()->constrained('blueprint_change_reviews')->restrictOnDelete();
            $table->jsonb('source_bundle')->nullable();
        });

        $templates = [
            'blueprint_author' => ['Blueprint Author', ['blueprints.view_any', 'blueprints.view', 'blueprints.author', 'blueprints.validate', 'blueprints.submit', 'knowledge.read']],
            'blueprint_reviewer' => ['Blueprint Reviewer', ['blueprints.view_any', 'blueprints.view', 'blueprints.review', 'blueprints.approve', 'blueprints.reject']],
            'blueprint_operator' => ['Blueprint Operator', ['blueprints.view_any', 'blueprints.view', 'blueprints.execute', 'virtual_machines.view_any', 'virtual_machines.view', 'virtual_machines.create', 'virtual_machines.manage', 'jobs.view_any', 'jobs.view']],
            'blueprint_operational_approver' => ['Blueprint Operational Approver', ['blueprints.view_any', 'blueprints.view', 'virtual_machines.view_any', 'virtual_machines.view', 'jobs.view_any', 'jobs.view', 'jobs.approve', 'jobs.reject', 'iac.view', 'iac.apply']],
        ];
        foreach ($templates as $name => [$label, $permissions]) {
            DB::table('roles')->insertOrIgnore([
                'name' => $name, 'label' => $label, 'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
                'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('blueprint_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_review_id');
            $table->dropColumn('source_bundle');
        });
        Schema::dropIfExists('blueprint_change_decisions');
        Schema::dropIfExists('blueprint_change_reviews');
        Schema::table('blueprints', function (Blueprint $table) {
            $table->dropColumn(['governance_required', 'draft_contributors']);
        });
    }
};
