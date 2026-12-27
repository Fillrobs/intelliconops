<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationStepRun extends Model
{
    public const PENDING = 'pending';

    public const READY = 'ready';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const WAITING_APPROVAL = 'waiting_approval';

    public const WAITING_RELEASE = 'waiting_release';

    public const RETRY_WAIT = 'retry_wait';

    public const SUCCEEDED = 'succeeded';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'automation_run_id', 'automation_workflow_version_step_id',
        'node_vm_id', 'parent_step_run_id', 'sequence_in_fanout',
        'provisioning_job_id', 'request_snapshot_id', 'sequence', 'status',
        'resolved_inputs', 'condition_result', 'outputs', 'verification_status', 'verification_results',
        'attempt_count', 'next_attempt_at', 'failure_class', 'retryable',
        'started_at', 'completed_at', 'error',
    ];

    protected function casts(): array
    {
        return [
            'node_vm_id' => 'integer',
            'parent_step_run_id' => 'integer',
            'sequence_in_fanout' => 'integer',
            'sequence' => 'integer',
            'attempt_count' => 'integer',
            'retryable' => 'boolean',
            'resolved_inputs' => 'array',
            'condition_result' => 'array',
            'outputs' => 'array',
            'verification_results' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'next_attempt_at' => 'datetime',
        ];
    }

    public function run()
    {
        return $this->belongsTo(AutomationRun::class, 'automation_run_id');
    }

    public function versionStep()
    {
        return $this->belongsTo(
            AutomationWorkflowVersionStep::class,
            'automation_workflow_version_step_id',
        );
    }

    public function provisioningJob()
    {
        return $this->belongsTo(ProvisioningJob::class);
    }

    public function requestSnapshot()
    {
        return $this->belongsTo(RequestSnapshot::class);
    }

    public function attempts()
    {
        return $this->hasMany(AutomationStepAttempt::class)->orderBy('attempt');
    }

    public function nodeVm()
    {
        return $this->belongsTo(VirtualMachine::class, 'node_vm_id');
    }

    public function parentStepRun()
    {
        return $this->belongsTo(self::class, 'parent_step_run_id');
    }

    public function childStepRuns()
    {
        return $this->hasMany(self::class, 'parent_step_run_id')->orderBy('sequence_in_fanout');
    }
}
