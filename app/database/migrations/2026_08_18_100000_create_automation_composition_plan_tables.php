<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_composition_plans', function (Blueprint $table) {
            $table->id();
            $table->string('prompt_sha256', 64);
            $table->text('goal');
            $table->string('provider');
            $table->string('os_family');
            $table->string('risk_level')->default('medium');
            $table->jsonb('plan_json')->nullable();
            $table->string('plan_checksum', 64)->nullable();
            $table->string('status')->default('draft')->index();
            $table->string('generator')->nullable();
            $table->string('model')->nullable();
            $table->jsonb('knowledge_source_ids')->nullable();
            $table->foreignId('automation_workflow_id')->nullable()
                ->constrained('automation_workflows')->nullOnDelete();
            $table->foreignId('automation_workflow_version_id')->nullable()
                ->constrained('automation_workflow_versions')->nullOnDelete();
            $table->text('error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('automation_composition_plan_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_composition_plan_id')
                ->constrained('automation_composition_plans')->cascadeOnDelete();
            $table->string('step_key', 64);
            $table->unsignedSmallInteger('sequence');
            $table->string('resolution');
            $table->foreignId('blueprint_id')->nullable()->constrained('blueprints')->nullOnDelete();
            $table->foreignId('blueprint_version_id')->nullable()
                ->constrained('blueprint_versions')->nullOnDelete();
            $table->foreignId('blueprint_ai_generation_id')->nullable()
                ->constrained('blueprint_ai_generations')->nullOnDelete();
            $table->string('status')->default('pending')->index();
            $table->jsonb('step_json');
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(
                ['automation_composition_plan_id', 'step_key'],
                'automation_composition_steps_plan_key_unique',
            );
            $table->unique(
                ['automation_composition_plan_id', 'sequence'],
                'automation_composition_steps_plan_sequence_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_composition_plan_steps');
        Schema::dropIfExists('automation_composition_plans');
    }
};
