<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_workflow_version_steps', function (Blueprint $table) {
            $table->jsonb('retry_policy')->nullable()->after('condition');
            $table->unsignedSmallInteger('timeout_seconds')->nullable()->after('retry_policy');
        });

        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempt_count')->default(0)->after('status');
            $table->timestamp('next_attempt_at')->nullable()->after('attempt_count')->index();
            $table->string('failure_class')->nullable()->after('verification_results')->index();
            $table->boolean('retryable')->default(false)->after('failure_class');
        });

        Schema::create('automation_step_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_step_run_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt');
            $table->foreignId('provisioning_job_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('request_snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->index();
            $table->string('failure_class')->nullable()->index();
            $table->boolean('retryable')->default(false);
            $table->text('decision_reason')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['automation_step_run_id', 'attempt'],
                'automation_step_attempts_step_attempt_unique',
            );
            $table->unique('provisioning_job_id', 'automation_step_attempts_job_unique');
            $table->unique('request_snapshot_id', 'automation_step_attempts_snapshot_unique');
        });

        DB::table('automation_step_runs')
            ->whereNotNull('provisioning_job_id')
            ->orderBy('id')
            ->chunkById(200, function ($stepRuns): void {
                foreach ($stepRuns as $stepRun) {
                    DB::table('automation_step_attempts')->insert([
                        'automation_step_run_id' => $stepRun->id,
                        'attempt' => 1,
                        'provisioning_job_id' => $stepRun->provisioning_job_id,
                        'request_snapshot_id' => $stepRun->request_snapshot_id,
                        'status' => $stepRun->status,
                        'failure_class' => null,
                        'retryable' => false,
                        'decision_reason' => 'Backfilled from the current Workflow step evidence.',
                        'scheduled_at' => $stepRun->created_at,
                        'started_at' => $stepRun->started_at,
                        'completed_at' => $stepRun->completed_at,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    DB::table('automation_step_runs')
                        ->where('id', $stepRun->id)
                        ->update(['attempt_count' => 1]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_step_attempts');

        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->dropIndex(['next_attempt_at']);
            $table->dropIndex(['failure_class']);
            $table->dropColumn(['attempt_count', 'next_attempt_at', 'failure_class', 'retryable']);
        });

        Schema::table('automation_workflow_version_steps', function (Blueprint $table) {
            $table->dropColumn(['retry_policy', 'timeout_seconds']);
        });
    }
};
