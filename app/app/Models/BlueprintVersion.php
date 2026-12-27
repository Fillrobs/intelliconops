<?php

namespace App\Models;

use App\Services\IacModuleSourceService;
use Illuminate\Database\Eloquent\Model;

class BlueprintVersion extends Model
{
    protected $attributes = [
        'output_schema' => '{"type":"object","properties":{},"required":[],"additionalProperties":false}',
    ];

    protected $fillable = [
        'blueprint_id', 'version', 'status', 'schema', 'output_schema', 'defaults',
        'ui_hints', 'day2_actions', 'workflow_definition', 'maintenance_actions', 'workflow_checksum',
        'change_log', 'created_by', 'published_at', 'bundle_checksum', 'validation_summary',
        'validated_by', 'approved_review_id', 'source_bundle',
    ];

    protected function casts(): array
    {
        return [
            'schema' => 'array',
            'output_schema' => 'array',
            'defaults' => 'array',
            'ui_hints' => 'array',
            'day2_actions' => 'array',
            'workflow_definition' => 'array',
            'maintenance_actions' => 'array',
            'published_at' => 'datetime',
            'validation_summary' => 'array',
            'source_bundle' => 'array',
        ];
    }

    public function blueprint()
    {
        return $this->belongsTo(Blueprint::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvedReview()
    {
        return $this->belongsTo(BlueprintChangeReview::class, 'approved_review_id');
    }

    public function isExecutionEligible(): bool
    {
        if ($this->status !== 'published' || ! $this->blueprint || $this->blueprint->status === 'retired') {
            return false;
        }

        if ($this->approved_review_id !== null) {
            return $this->approvedReview?->status === BlueprintChangeReview::APPROVED
                && IacModuleSourceService::hasPins($this->source_bundle['spec'] ?? [
                    'workflow_definition' => $this->workflow_definition, 'maintenance_actions' => $this->maintenance_actions,
                ]);
        }

        return ! $this->blueprint->catalogue_review_required && ! config('governance.require_approved_versions');
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            if ($version->getOriginal('approved_review_id') !== null && $version->isDirty()) {
                throw new \RuntimeException('An independently approved Blueprint version is immutable.');
            }
        });
        static::deleting(function (self $version): void {
            if ($version->approved_review_id !== null) {
                throw new \RuntimeException('An independently approved Blueprint version must be retained.');
            }
        });
    }

    public function getStatusBadgeAttribute(): string
    {
        return match ($this->status) {
            'published' => 'success',
            'draft' => 'secondary',
            'deprecated' => 'warning',
            'retired' => 'danger',
            default => 'dark',
        };
    }

    public function getIsCurrentAttribute(): bool
    {
        return $this->blueprint->version === $this->version;
    }
}
