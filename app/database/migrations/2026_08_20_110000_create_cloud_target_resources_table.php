<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_target_resources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cloud_target_id')->constrained('cloud_targets')->cascadeOnDelete();
            $table->string('provider_resource_id', 255); // e.g. Hyper-V VMId GUID
            $table->string('resource_type', 32)->default('virtual_machine');
            $table->string('name', 255);
            $table->string('state', 64)->nullable();   // Running, Off, Stopped, etc.
            $table->string('lifecycle_status', 16)->default('active'); // active, missing, deleted
            $table->jsonb('provider_data')->nullable(); // full normalised agent payload
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['cloud_target_id', 'provider_resource_id'], 'ctr_target_resource_unique');
            $table->index(['cloud_target_id', 'resource_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_target_resources');
    }
};
