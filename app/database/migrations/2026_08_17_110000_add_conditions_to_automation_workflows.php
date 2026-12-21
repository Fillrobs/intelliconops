<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_workflow_version_steps', function (Blueprint $table) {
            $table->jsonb('condition')->nullable()->after('input_mapping');
        });
        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->jsonb('condition_result')->nullable()->after('resolved_inputs');
        });
    }

    public function down(): void
    {
        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->dropColumn('condition_result');
        });
        Schema::table('automation_workflow_version_steps', function (Blueprint $table) {
            $table->dropColumn('condition');
        });
    }
};
