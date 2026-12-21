<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class VirtualMachine extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'vm_group_id', 'cloud_account_id', 'cloud_target_id', 'blueprint_id', 'iac_deployment_id', 'owner_user_id', 'name', 'provider',
        'external_id', 'status', 'origin', 'desired_state', 'observed_state',
        'last_applied_state', 'drift_status', 'region', 'resource_group_name', 'size',
        'image', 'os_disk_gb', 'network', 'metadata', 'private_ip', 'public_ip',
        'last_synced_at', 'last_discovered_at', 'lease_expires_at', 'lease_notified_at',
        'monthly_cost_estimate', 'cost_currency', 'cost_breakdown',
    ];

    protected function casts(): array
    {
        return [
            'network' => 'array',
            'metadata' => 'array',
            'desired_state' => 'array',
            'observed_state' => 'array',
            'last_applied_state' => 'array',
            'cost_breakdown' => 'array',
            'last_synced_at' => 'datetime',
            'last_discovered_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'lease_notified_at' => 'datetime',
        ];
    }

    public function group()
    {
        return $this->belongsTo(VmGroup::class, 'vm_group_id');
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function cloudAccount()
    {
        return $this->belongsTo(CloudAccount::class);
    }

    public function cloudTarget()
    {
        return $this->belongsTo(CloudTarget::class, 'cloud_target_id');
    }

    public function blueprint()
    {
        return $this->belongsTo(Blueprint::class);
    }

    public function iacDeployment()
    {
        return $this->belongsTo(IacDeployment::class);
    }

    public function schedules()
    {
        return $this->hasMany(VmSchedule::class);
    }

    public function jobs()
    {
        return $this->hasMany(ProvisioningJob::class);
    }

    public function provisioningResources()
    {
        return $this->hasMany(ProvisioningJobResource::class);
    }

    public function aiDay2Operations()
    {
        return $this->hasMany(AiDay2Operation::class, 'vm_id');
    }

    public function azureBastionUrl(): ?string
    {
        if ($this->provider !== 'azure' || blank($this->external_id) || blank($this->cloudAccount?->tenant_id)) {
            return null;
        }

        $username = config('services.azure.admin_username', 'intelliconops');

        return 'https://portal.azure.com/#@'.$this->cloudAccount->tenant_id
            .'/resource'.$this->external_id
            .'/bastionHost?username='.urlencode($username);
    }

    public function getLeaseStatusAttribute(): ?array
    {
        if (! $this->lease_expires_at) {
            return null;
        }

        $daysLeft = (int) round(now()->diffInHours($this->lease_expires_at, false) / 24, 0);
        $isExpired = $this->lease_expires_at->isPast();

        return [
            'expires_at' => $this->lease_expires_at->format('Y-m-d'),
            'days_left' => $daysLeft,
            'is_expired' => $isExpired,
            'is_critical' => $daysLeft <= 1 && ! $isExpired,
            'is_warning' => $daysLeft <= 7 && $daysLeft > 1 && ! $isExpired,
            'label' => $isExpired ? 'Expired' : ($daysLeft <= 1 ? 'Expires today' : "Expires in {$daysLeft}d"),
        ];
    }
}
