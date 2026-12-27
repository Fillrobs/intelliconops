<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationRun extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const WAITING_APPROVAL = 'waiting_approval';

    public const WAITING_RELEASE = 'waiting_release';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'automation_workflow_id', 'automation_workflow_version_id', 'virtual_machine_id',
        'target_set', 'provisioning_specs', 'status', 'workflow_inputs', 'context', 'started_by', 'started_at',
        'completed_at', 'error',
    ];

    protected function casts(): array
    {
        return [
            'target_set' => 'array',
            'provisioning_specs' => 'array',
            'workflow_inputs' => 'array',
            'context' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function workflow()
    {
        return $this->belongsTo(AutomationWorkflow::class, 'automation_workflow_id');
    }

    public function version()
    {
        return $this->belongsTo(AutomationWorkflowVersion::class, 'automation_workflow_version_id');
    }

    public function virtualMachine()
    {
        return $this->belongsTo(VirtualMachine::class);
    }

    public function starter()
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function stepRuns()
    {
        return $this->hasMany(AutomationStepRun::class)->orderBy('sequence');
    }
}
