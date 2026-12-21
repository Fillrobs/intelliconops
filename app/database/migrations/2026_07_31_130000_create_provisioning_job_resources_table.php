<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provisioning_job_resources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provisioning_job_id')->constrained()->cascadeOnDelete();
            $table->foreignId('virtual_machine_id')->nullable()->constrained()->nullOnDelete();
            $table->char('resource_key', 64);
            $table->string('provider');
            $table->string('resource_type');
            $table->string('name');
            $table->text('resource_id')->nullable();
            $table->string('phase');
            $table->string('status')->index();
            $table->boolean('created_by_job')->default(false)->index();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['provisioning_job_id', 'resource_key']);
            $table->index(['provider', 'resource_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provisioning_job_resources');
    }
};
