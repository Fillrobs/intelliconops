<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkflowStep extends Model
{
    protected $fillable = [
        'workflow_run_id', 'name', 'step_key', 'phase', 'step_type', 'status', 'sequence',
        'attempts', 'max_attempts', 'timeout_seconds', 'failure_behavior', 'inputs', 'definition', 'outputs', 'error',
        'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'inputs' => 'array',
            'definition' => 'array',
            'outputs' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function run()
    {
        return $this->belongsTo(WorkflowRun::class, 'workflow_run_id');
    }

    public function iacDeployment()
    {
        return $this->hasOne(IacDeployment::class);
    }

    public function succeed(?array $outputs = null): void
    {
        $this->update([
            'status' => 'succeeded',
            'outputs' => $outputs,
            'finished_at' => now(),
        ]);
    }

    public function start(): void
    {
        $this->update([
            'status' => 'running',
            'attempts' => $this->attempts + 1,
            'error' => null,
            'started_at' => now(),
            'finished_at' => null,
        ]);
    }

    public function fail(string $error, ?array $outputs = null): void
    {
        $this->update([
            'status' => 'failed',
            'error' => $error,
            'outputs' => $outputs,
            'finished_at' => now(),
        ]);
    }

    public function skip(string $reason): void
    {
        $this->update([
            'status' => 'skipped',
            'error' => $reason,
            'finished_at' => now(),
        ]);
    }

    public function cancel(string $reason): void
    {
        $this->update([
            'status' => 'cancelled',
            'error' => $reason,
            'finished_at' => now(),
        ]);
    }

    public function retry(): void
    {
        $this->start();
    }

    public function waitForApproval(array $outputs): void
    {
        $this->update([
            'status' => 'waiting_approval',
            'outputs' => $outputs,
            'error' => null,
            'finished_at' => null,
        ]);
    }

    public function getStatusBadgeAttribute(): string
    {
        return match ($this->status) {
            'succeeded' => 'success',
            'running' => 'primary',
            'waiting_approval' => 'warning',
            'failed' => 'danger',
            'skipped' => 'secondary',
            'cancelled' => 'secondary',
            'pending' => 'light',
            default => 'dark',
        };
    }
}
