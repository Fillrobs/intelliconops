<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class AutomationWorkflowVersionStep extends Model
{
    protected $fillable = [
        'automation_workflow_version_id', 'blueprint_version_id', 'step_key',
        'name', 'sequence', 'input_mapping', 'condition', 'retry_policy', 'timeout_seconds',
        'approval_required', 'execution_target', 'target_role', 'fan_out', 'aggregate_inputs',
        'join_on',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'input_mapping' => 'array',
            'condition' => 'array',
            'retry_policy' => 'array',
            'timeout_seconds' => 'integer',
            'approval_required' => 'boolean',
            'fan_out' => 'boolean',
            'aggregate_inputs' => 'array',
            'join_on' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $step) => $step->ensureVersionIsMutable());
        static::deleting(fn (self $step) => $step->ensureVersionIsMutable());
    }

    public function version()
    {
        return $this->belongsTo(AutomationWorkflowVersion::class, 'automation_workflow_version_id');
    }

    public function blueprintVersion()
    {
        return $this->belongsTo(BlueprintVersion::class);
    }

    public function runs()
    {
        return $this->hasMany(AutomationStepRun::class, 'automation_workflow_version_step_id');
    }

    private function ensureVersionIsMutable(): void
    {
        $status = $this->version()->value('status');
        if ($status !== AutomationWorkflowVersion::DRAFT) {
            throw new LogicException('Steps in a published Automation Workflow version are immutable.');
        }
    }
}
