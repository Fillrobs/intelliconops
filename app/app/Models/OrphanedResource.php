<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrphanedResource extends Model
{
    protected $fillable = [
        'cloud_account_id', 'provider', 'resource_type', 'name', 'resource_id',
        'resource_group', 'region', 'status', 'size_gb', 'sku', 'ip_address',
        'created_in_provider_at', 'monthly_cost_estimate', 'discovered_at',
        'cleaned_up_at', 'cleanup_job_id', 'raw',
    ];

    protected function casts(): array
    {
        return [
            'size_gb' => 'integer',
            'monthly_cost_estimate' => 'decimal:4',
            'discovered_at' => 'datetime',
            'cleaned_up_at' => 'datetime',
            'created_in_provider_at' => 'datetime',
            'raw' => 'array',
        ];
    }

    public function cloudAccount()
    {
        return $this->belongsTo(CloudAccount::class);
    }

    public function cleanupJob()
    {
        return $this->belongsTo(ProvisioningJob::class, 'cleanup_job_id');
    }

    public function scopeUncleaned($query)
    {
        return $query->whereNull('cleaned_up_at');
    }

    public function scopeCleaned($query)
    {
        return $query->whereNotNull('cleaned_up_at');
    }

    public function getIsCleanedAttribute(): bool
    {
        return $this->cleaned_up_at !== null;
    }

    public function getTypeLabelAttribute(): string
    {
        return match ($this->resource_type) {
            'managed_disk' => 'Managed Disk',
            'network_interface' => 'Network Interface',
            'public_ip_address' => 'Public IP Address',
            default => str($this->resource_type)->headline(),
        };
    }

    public function getMonthlyCostFormattedAttribute(): string
    {
        if ($this->monthly_cost_estimate === null) {
            return '—';
        }

        return '$'.number_format((float) $this->monthly_cost_estimate, 2);
    }
}
