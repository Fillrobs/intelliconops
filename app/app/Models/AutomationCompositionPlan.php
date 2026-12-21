<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationCompositionPlan extends Model
{
    public const DRAFT = 'draft';

    public const GENERATING = 'generating';

    public const PLAN_READY = 'plan_ready';

    public const APPROVED = 'approved';

    public const AWAITING_REVIEW = 'awaiting_review';

    public const EXECUTING = 'executing';

    public const PUBLISHED = 'published';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'prompt_sha256', 'prompt', 'goal', 'provider', 'os_family', 'environment', 'risk_level',
        'plan_json', 'plan_checksum', 'status', 'generator', 'model',
        'knowledge_source_ids', 'automation_workflow_id', 'automation_workflow_version_id',
        'error', 'created_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'plan_json' => 'array',
            'knowledge_source_ids' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    public function steps()
    {
        return $this->hasMany(AutomationCompositionPlanStep::class)->orderBy('sequence');
    }

    public function workflow()
    {
        return $this->belongsTo(AutomationWorkflow::class, 'automation_workflow_id');
    }

    public function version()
    {
        return $this->belongsTo(AutomationWorkflowVersion::class, 'automation_workflow_version_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
