<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fan-out children share their parent step's sequence and version step, so
     * the top-level uniqueness invariants must only apply to parent records. The
     * partial unique indexes below are supported by both PostgreSQL and SQLite.
     */
    public function up(): void
    {
        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->dropUnique('automation_step_runs_run_step_unique');
            $table->dropUnique('automation_step_runs_run_sequence_unique');
        });

        DB::statement('CREATE UNIQUE INDEX automation_step_runs_run_step_unique ON automation_step_runs (automation_run_id, automation_workflow_version_step_id) WHERE parent_step_run_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX automation_step_runs_run_sequence_unique ON automation_step_runs (automation_run_id, sequence) WHERE parent_step_run_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX automation_step_runs_parent_fanout_unique ON automation_step_runs (parent_step_run_id, sequence_in_fanout) WHERE parent_step_run_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS automation_step_runs_parent_fanout_unique');
        DB::statement('DROP INDEX IF EXISTS automation_step_runs_run_sequence_unique');
        DB::statement('DROP INDEX IF EXISTS automation_step_runs_run_step_unique');

        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->unique(
                ['automation_run_id', 'automation_workflow_version_step_id'],
                'automation_step_runs_run_step_unique',
            );
            $table->unique(
                ['automation_run_id', 'sequence'],
                'automation_step_runs_run_sequence_unique',
            );
        });
    }
};
