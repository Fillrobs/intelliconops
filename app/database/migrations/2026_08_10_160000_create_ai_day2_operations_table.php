<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_day2_operations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('vm_id')->constrained('virtual_machines')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('original_prompt');
            $table->text('ai_summary')->nullable();
            $table->string('risk_level', 16)->default('low'); // low, medium, high
            $table->string('status', 32)->default('draft');   // draft, generated, awaiting_approval, approved, running, verifying, completed, failed, cancelled
            $table->jsonb('plan_json')->nullable();            // structured plan from DeepSeek
            $table->text('generated_ansible')->nullable();     // generated Ansible YAML
            $table->text('generated_python')->nullable();      // generated Python tasks
            $table->text('generated_opentofu')->nullable();    // generated OpenTofu HCL (stored but not applied without separate workflow)
            $table->boolean('requires_approval')->default(true);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('execution_log')->nullable();
            $table->jsonb('verification_result')->nullable();  // structured verification output
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index('vm_id');
            $table->index('status');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_day2_operations');
    }
};
