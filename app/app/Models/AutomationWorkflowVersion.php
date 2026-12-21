<?php

namespace App\Models;

use App\Services\AutomationWorkflowDefinitionValidator;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class AutomationWorkflowVersion extends Model
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const DEPRECATED = 'deprecated';

    public const RETIRED = 'retired';

    protected $fillable = [
        'automation_workflow_id', 'version', 'status', 'input_schema', 'target_roles',
        'definition_checksum', 'change_log', 'created_by', 'published_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'input_schema' => 'array',
            'target_roles' => 'array',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            $originalStatus = $version->getOriginal('status');
            if ($originalStatus === self::DRAFT && $version->isDirty('status') && $version->status === self::PUBLISHED) {
                if (! $version->published_at) {
                    throw new LogicException('Published Automation Workflow versions require a publication timestamp.');
                }
                $validated = app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version);
                if (! hash_equals($validated['checksum'], (string) $version->definition_checksum)) {
                    throw new LogicException('Automation Workflow definition checksum does not match its persisted steps.');
                }
            }
            if (! in_array($originalStatus, [self::PUBLISHED, self::DEPRECATED, self::RETIRED], true)) {
                return;
            }

            $changedDefinitionFields = array_diff(array_keys($version->getDirty()), ['status', 'updated_at']);
            if ($changedDefinitionFields !== []) {
                throw new LogicException('Published Automation Workflow versions are immutable.');
            }

            $allowedTransitions = match ($originalStatus) {
                self::PUBLISHED => [self::DEPRECATED, self::RETIRED],
                self::DEPRECATED => [self::RETIRED],
                default => [],
            };
            if ($version->isDirty('status') && ! in_array($version->status, $allowedTransitions, true)) {
                throw new LogicException("Automation Workflow version cannot transition from {$originalStatus} to {$version->status}.");
            }
        });

        static::deleting(function (self $version): void {
            if ($version->status !== self::DRAFT) {
                throw new LogicException('Published Automation Workflow versions cannot be deleted.');
            }
        });
    }

    public function workflow()
    {
        return $this->belongsTo(AutomationWorkflow::class, 'automation_workflow_id');
    }

    public function steps()
    {
        return $this->hasMany(AutomationWorkflowVersionStep::class)->orderBy('sequence');
    }

    public function runs()
    {
        return $this->hasMany(AutomationRun::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getIsPublishedAttribute(): bool
    {
        return $this->status === self::PUBLISHED && $this->published_at !== null;
    }
}
