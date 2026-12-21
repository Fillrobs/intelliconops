<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationCompositionPlanStep extends Model
{
    public const REUSE = 'reuse';

    public const AUTHOR = 'author';

    public const PENDING = 'pending';

    public const RESOLVED = 'resolved';

    public const AUTHORING = 'authoring';

    public const AUTHORED = 'authored';

    public const AWAITING_REVIEW = 'awaiting_review';

    public const PUBLISHED = 'published';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $fillable = [
        'automation_composition_plan_id', 'step_key', 'sequence', 'resolution',
        'blueprint_id', 'blueprint_version_id', 'blueprint_ai_generation_id',
        'status', 'step_json', 'error',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'step_json' => 'array',
        ];
    }

    public function plan()
    {
        return $this->belongsTo(AutomationCompositionPlan::class, 'automation_composition_plan_id');
    }

    public function blueprint()
    {
        return $this->belongsTo(Blueprint::class);
    }

    public function blueprintVersion()
    {
        return $this->belongsTo(BlueprintVersion::class);
    }

    public function generation()
    {
        return $this->belongsTo(BlueprintAiGeneration::class, 'blueprint_ai_generation_id');
    }
}
