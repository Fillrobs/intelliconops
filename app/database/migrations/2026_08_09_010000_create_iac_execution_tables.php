<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iac_deployments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('cloud_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('blueprint_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 128);
            $table->text('description')->nullable();
            $table->string('execution_engine', 32)->default('opentofu');
            $table->string('cloud_provider', 16);
            $table->string('module_key', 128);
            $table->string('module_version', 32);
            $table->string('state_backend_type', 32)->default('local');
            $table->text('state_backend_reference')->nullable();
            $table->string('status', 32)->default('draft')->index();
            $table->uuid('working_directory_key')->unique();
            $table->json('inputs')->nullable();
            $table->char('configuration_hash', 64);
            $table->uuid('last_successful_run_id')->nullable()->index();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['cloud_account_id', 'name']);
            $table->index(['module_key', 'module_version']);
        });

        Schema::create('iac_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('iac_deployment_id')->constrained('iac_deployments')->cascadeOnDelete();
            $table->string('operation', 32);
            $table->string('status', 32)->index();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->integer('exit_code')->nullable();
            $table->string('opentofu_version', 32)->nullable();
            $table->char('configuration_hash', 64);
            $table->char('plan_hash', 64)->nullable();
            $table->unsignedInteger('add_count')->nullable();
            $table->unsignedInteger('change_count')->nullable();
            $table->unsignedInteger('destroy_count')->nullable();
            $table->unsignedInteger('replace_count')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_summary')->nullable();
            $table->json('result')->nullable();
            $table->text('log_reference')->nullable();
            $table->text('plan_json_reference')->nullable();
            $table->text('saved_plan_reference')->nullable();
            $table->timestamps();
            $table->index(['iac_deployment_id', 'created_at']);
        });

        Schema::create('iac_resources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('iac_deployment_id')->constrained('iac_deployments')->cascadeOnDelete();
            $table->foreignUuid('last_seen_run_id')->nullable()->constrained('iac_runs')->nullOnDelete();
            $table->string('address', 512);
            $table->string('resource_type', 128);
            $table->string('provider_name', 128)->nullable();
            $table->string('provider_resource_type', 128)->nullable();
            $table->text('external_id')->nullable();
            $table->string('display_name', 255)->nullable();
            $table->string('cloud_provider', 16);
            $table->string('region', 128)->nullable();
            $table->json('sanitized_attributes')->nullable();
            $table->timestamps();
            $table->unique(['iac_deployment_id', 'address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iac_resources');
        Schema::dropIfExists('iac_runs');
        Schema::dropIfExists('iac_deployments');
    }
};
