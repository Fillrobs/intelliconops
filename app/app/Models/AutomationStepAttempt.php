<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationStepAttempt extends Model
{
    protected $fillable = [
        'automation_step_run_id', 'attempt', 'provisioning_job_id', 'request_snapshot_id',
        'status', 'failure_class', 'retryable', 'decision_reason', 'scheduled_at',
        'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'retryable' => 'boolean',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function stepRun()
    {
        return $this->belongsTo(AutomationStepRun::class, 'automation_step_run_id');
    }

    public function provisioningJob()
    {
        return $this->belongsTo(ProvisioningJob::class);
    }

    public function requestSnapshot()
    {
        return $this->belongsTo(RequestSnapshot::class);
    }
}
