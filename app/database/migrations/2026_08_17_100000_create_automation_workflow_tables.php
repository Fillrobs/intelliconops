<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_workflows', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('label');
            $table->text('description')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->string('status')->default('draft')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('automation_workflow_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_workflow_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('status')->default('draft')->index();
            $table->jsonb('input_schema');
            $table->string('definition_checksum', 64);
            $table->text('change_log')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['automation_workflow_id', 'version'],
                'automation_wf_versions_workflow_version_unique',
            );
        });

        Schema::create('automation_workflow_version_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_workflow_version_id')
                ->constrained('automation_workflow_versions')->cascadeOnDelete();
            $table->foreignId('blueprint_version_id')->constrained('blueprint_versions')->restrictOnDelete();
            $table->string('step_key', 64);
            $table->string('name', 128);
            $table->unsignedSmallInteger('sequence');
            $table->jsonb('input_mapping');
            $table->boolean('approval_required')->default(false);
            $table->string('execution_target')->default('selected_vm');
            $table->timestamps();

            $table->unique(
                ['automation_workflow_version_id', 'step_key'],
                'automation_wf_steps_version_key_unique',
            );
            $table->unique(
                ['automation_workflow_version_id', 'sequence'],
                'automation_wf_steps_version_sequence_unique',
            );
        });

        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_workflow_id')->constrained()->restrictOnDelete();
            $table->foreignId('automation_workflow_version_id')
                ->constrained('automation_workflow_versions')->restrictOnDelete();
            $table->foreignId('virtual_machine_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->default('queued')->index();
            $table->jsonb('workflow_inputs');
            $table->jsonb('context');
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(
                ['automation_workflow_version_id', 'status'],
                'automation_runs_version_status_index',
            );
        });

        Schema::create('automation_step_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_workflow_version_step_id')
                ->constrained('automation_workflow_version_steps')->restrictOnDelete();
            $table->foreignId('provisioning_job_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('request_snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('status')->default('pending')->index();
            $table->jsonb('resolved_inputs')->nullable();
            $table->jsonb('outputs')->nullable();
            $table->string('verification_status')->nullable();
            $table->jsonb('verification_results')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(
                ['automation_run_id', 'automation_workflow_version_step_id'],
                'automation_step_runs_run_step_unique',
            );
            $table->unique('provisioning_job_id', 'automation_step_runs_job_unique');
            $table->unique('request_snapshot_id', 'automation_step_runs_snapshot_unique');
            $table->unique(
                ['automation_run_id', 'sequence'],
                'automation_step_runs_run_sequence_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_step_runs');
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_workflow_version_steps');
        Schema::dropIfExists('automation_workflow_versions');
        Schema::dropIfExists('automation_workflows');
    }
};
