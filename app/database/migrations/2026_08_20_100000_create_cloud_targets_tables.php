<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_types', function (Blueprint $table) {
            $table->id();
            $table->string('key', 32)->unique();
            $table->string('name', 100);
            $table->string('category', 32); // public_cloud, virtualisation, private_cloud
            $table->text('description')->nullable();
            $table->string('icon', 32)->nullable();
            $table->string('driver', 32);   // matches a ProviderDriver class key
            $table->string('status', 16)->default('planned'); // available, beta, planned
            $table->jsonb('capabilities')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->timestamps();
        });

        Schema::create('cloud_targets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 100);
            $table->foreignId('provider_type_id')->constrained('provider_types')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->string('endpoint', 500)->nullable();     // agent URL, API endpoint, etc.
            $table->string('region', 100)->nullable();
            $table->string('environment', 32)->nullable();   // production, staging, development, lab
            $table->string('connection_method', 32)->nullable(); // https, agent, sdk
            $table->jsonb('configuration')->nullable();      // non-secret provider config
            $table->string('credential_reference', 255)->nullable(); // references WorkflowSecret slug
            $table->boolean('enabled')->default(true);
            $table->string('status', 32)->default('unconfigured'); // unconfigured, connected, warning, failed, disabled
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->unsignedInteger('resource_count')->default(0);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('cloud_target_health_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cloud_target_id')->constrained('cloud_targets')->cascadeOnDelete();
            $table->string('status', 16);          // ok, warning, failed
            $table->text('message')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->jsonb('details')->nullable();
            $table->timestamp('checked_at')->useCurrent();
            $table->index(['cloud_target_id', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_target_health_checks');
        Schema::dropIfExists('cloud_targets');
        Schema::dropIfExists('provider_types');
    }
};
