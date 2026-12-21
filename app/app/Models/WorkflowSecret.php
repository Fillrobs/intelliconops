<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkflowSecret extends Model
{
    protected $fillable = [
        'name', 'label', 'type', 'purpose', 'value', 'version', 'active',
        'expires_at', 'rotated_at', 'last_used_at', 'use_count', 'created_by',
        'rotated_by', 'revoked_by', 'revoked_at',
    ];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return [
            'value' => 'encrypted',
            'active' => 'boolean',
            'expires_at' => 'datetime',
            'rotated_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'version' => 'integer',
            'use_count' => 'integer',
        ];
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function rotator()
    {
        return $this->belongsTo(User::class, 'rotated_by');
    }

    public function reference(): string
    {
        return 'vault://'.$this->name;
    }

    public function isAvailable(): bool
    {
        return $this->active && ! $this->revoked_at && (! $this->expires_at || $this->expires_at->isFuture());
    }
}
