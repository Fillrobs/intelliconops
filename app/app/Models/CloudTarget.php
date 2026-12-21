<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class CloudTarget extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid', 'name', 'provider_type_id', 'description', 'endpoint', 'region',
        'environment', 'connection_method', 'configuration', 'credential_reference',
        'enabled', 'status', 'last_checked_at', 'last_sync_at', 'resource_count',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'configuration' => 'array',
            'enabled' => 'boolean',
            'last_checked_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'resource_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $target) {
            if (empty($target->uuid)) {
                $target->uuid = (string) Str::uuid();
            }
        });
    }

    public function providerType()
    {
        return $this->belongsTo(ProviderType::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function healthChecks()
    {
        return $this->hasMany(CloudTargetHealthCheck::class);
    }

    public function latestHealthCheck()
    {
        return $this->hasOne(CloudTargetHealthCheck::class)->latestOfMany('checked_at');
    }

    public function statusBadge(): string
    {
        return match ($this->status) {
            'connected' => 'success',
            'warning' => 'warning',
            'failed' => 'danger',
            'disabled' => 'secondary',
            default => 'secondary',
        };
    }

    public function statusIcon(): string
    {
        return match ($this->status) {
            'connected' => 'bi-check-circle-fill text-success',
            'warning' => 'bi-exclamation-triangle-fill text-warning',
            'failed' => 'bi-x-circle-fill text-danger',
            default => 'bi-circle text-secondary',
        };
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
