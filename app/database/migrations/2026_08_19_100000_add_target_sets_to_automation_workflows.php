<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_runs', function (Blueprint $table) {
            $table->jsonb('target_set')->nullable()->after('virtual_machine_id');
        });

        Schema::table('automation_workflow_version_steps', function (Blueprint $table) {
            $table->string('target_role', 64)->nullable()->after('execution_target');
            $table->boolean('fan_out')->default(false)->after('target_role');
            $table->jsonb('aggregate_inputs')->nullable()->after('fan_out');
        });

        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->foreignId('node_vm_id')->nullable()->after('automation_workflow_version_step_id')
                ->constrained('virtual_machines')->nullOnDelete();
            $table->foreignId('parent_step_run_id')->nullable()->after('node_vm_id')
                ->constrained('automation_step_runs')->nullOnDelete();
            $table->unsignedSmallInteger('sequence_in_fanout')->nullable()->after('parent_step_run_id');

            $table->index('node_vm_id', 'automation_step_runs_node_vm_index');
            $table->index('parent_step_run_id', 'automation_step_runs_parent_index');
        });
    }

    public function down(): void
    {
        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->dropIndex('automation_step_runs_node_vm_index');
            $table->dropIndex('automation_step_runs_parent_index');
            $table->dropConstrainedForeignId('node_vm_id');
            $table->dropConstrainedForeignId('parent_step_run_id');
            $table->dropColumn('sequence_in_fanout');
        });

        Schema::table('automation_workflow_version_steps', function (Blueprint $table) {
            $table->dropColumn(['target_role', 'fan_out', 'aggregate_inputs']);
        });

        Schema::table('automation_runs', function (Blueprint $table) {
            $table->dropColumn('target_set');
        });
    }
};
