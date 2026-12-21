<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orphaned_resources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cloud_account_id')->constrained()->cascadeOnDelete();
            $table->string('provider')->default('azure');
            $table->string('resource_type')->index();  // managed_disk, network_interface, public_ip_address
            $table->string('name');
            $table->string('resource_id')->nullable(); // Azure resource ID
            $table->string('resource_group');
            $table->string('region')->nullable();
            $table->string('status')->nullable();       // provisioning state from Azure
            $table->unsignedInteger('size_gb')->nullable(); // for disks
            $table->string('sku')->nullable();           // SKU/tier
            $table->string('ip_address')->nullable();    // for public IPs
            $table->timestamp('created_in_provider_at')->nullable(); // when Azure created it
            $table->decimal('monthly_cost_estimate', 10, 4)->nullable();
            $table->timestamp('discovered_at')->nullable();
            $table->timestamp('cleaned_up_at')->nullable();
            $table->unsignedBigInteger('cleanup_job_id')->nullable();
            $table->jsonb('raw')->nullable();
            $table->timestamps();

            $table->unique(['cloud_account_id', 'resource_id']);
            $table->index(['provider', 'resource_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orphaned_resources');
    }
};
