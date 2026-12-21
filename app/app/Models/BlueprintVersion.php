<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlueprintVersion extends Model
{
    protected $attributes = [
        'output_schema' => '{"type":"object","properties":{},"required":[],"additionalProperties":false}',
    ];

    protected $fillable = [
        'blueprint_id', 'version', 'status', 'schema', 'output_schema', 'defaults',
        'ui_hints', 'day2_actions', 'workflow_definition', 'maintenance_actions', 'workflow_checksum',
        'change_log', 'created_by', 'published_at',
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
