<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class IacResource extends Model
{
    use HasUuids;

    protected $fillable = [
        'iac_deployment_id', 'last_seen_run_id', 'address', 'resource_type',
        'provider_name', 'provider_resource_type', 'external_id', 'display_name',
        'cloud_provider', 'region', 'sanitized_attributes', 'sensitive_attributes_removed',
    ];

    protected function casts(): array
    {
        return [
            'sanitized_attributes' => 'array',
            'sensitive_attributes_removed' => 'boolean',
        ];
    }

    public function deployment()
    {
        return $this->belongsTo(IacDeployment::class, 'iac_deployment_id');
    }

    public function lastSeenRun()
    {
        return $this->belongsTo(IacRun::class, 'last_seen_run_id');
    }
}
