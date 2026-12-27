<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blueprint_operational_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provisioning_job_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('actor_snapshot');
            $table->string('subject_type', 24);
            $table->string('subject_reference', 64);
            $table->string('request_checksum', 64);
            $table->string('plan_hash', 64)->nullable();
            $table->string('decision', 24);
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->unique(['provisioning_job_id', 'subject_type', 'subject_reference'], 'blueprint_operation_decision_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_operational_decisions');
    }
};
