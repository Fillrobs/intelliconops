<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_runs', function (Blueprint $table) {
            $table->jsonb('provisioning_specs')->nullable()->after('target_set');
        });

        Schema::table('iac_deployments', function (Blueprint $table) {
            $table->foreignId('automation_run_id')->nullable()
                ->after('workflow_step_id')->constrained('automation_runs')->nullOnDelete();
            $table->index('automation_run_id', 'iac_deployments_automation_run_index');
        });
    }

    public function down(): void
    {
        Schema::table('iac_deployments', function (Blueprint $table) {
            $table->dropIndex('iac_deployments_automation_run_index');
            $table->dropConstrainedForeignId('automation_run_id');
        });

        Schema::table('automation_runs', function (Blueprint $table) {
            $table->dropColumn('provisioning_specs');
        });
    }
};
