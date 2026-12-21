<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provisioning_job_id')->constrained()->cascadeOnDelete();
            $table->foreignId('virtual_machine_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action');
            $table->string('status')->default('pending')->index();
            $table->jsonb('context')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('workflow_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_run_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phase');  // preflight, provision, post_provision, compensate
            $table->string('status')->default('pending')->index();
            $table->unsignedInteger('sequence')->default(0);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->jsonb('inputs')->nullable();
            $table->jsonb('outputs')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_steps');
        Schema::dropIfExists('workflow_runs');
    }
};
