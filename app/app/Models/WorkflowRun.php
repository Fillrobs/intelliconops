<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkflowRun extends Model
{
    protected $fillable = [
        'provisioning_job_id', 'virtual_machine_id', 'action',
        'status', 'context', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function job()
    {
        return $this->belongsTo(ProvisioningJob::class, 'provisioning_job_id');
    }

    public function virtualMachine()
    {
        return $this->belongsTo(VirtualMachine::class);
    }

    public function steps()
    {
        return $this->hasMany(WorkflowStep::class)->orderBy('sequence');
    }

    /**
     * Create a new step and advance to running.
     */
    public function addStep(string $name, string $phase, int $sequence, ?array $inputs = null, array $attributes = []): WorkflowStep
    {
        return $this->steps()->create([
            'name' => $name,
            'phase' => $phase,
            'sequence' => $sequence,
            'status' => 'pending',
            'inputs' => $inputs,
            ...$attributes,
        ]);
    }

    /**
     * Mark as finished.
     */
    public function finish(string $status): void
    {
        $this->update([
            'status' => $status,
            'finished_at' => now(),
        ]);
    }

    /**
     * Resume the workflow from the first failed step.
     * Succeeded steps are left untouched. The first failed step
     * is retried, and the run status is set back to running.
     *
     * @return WorkflowStep|null The step being retried, or null if nothing to resume.
     */
    public function resume(): ?WorkflowStep
    {
        $failedStep = $this->steps()->where('status', 'failed')->orderBy('sequence')->first();

        if (! $failedStep) {
            return null;
        }

        // Retry the failed step
        $failedStep->retry();

        // Reset the run
        $this->update([
            'status' => 'running',
            'finished_at' => null,
        ]);

        return $failedStep;
    }

    /**
     * Get a summary of the workflow for display.
     */
    public function summary(): array
    {
        $steps = $this->steps;
        $total = $steps->count();
        $succeeded = $steps->where('status', 'succeeded')->count();
        $failed = $steps->where('status', 'failed')->count();
        $running = $steps->where('status', 'running')->count();

        return compact('total', 'succeeded', 'failed', 'running');
    }
}
