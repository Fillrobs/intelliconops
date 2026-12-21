<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProvisioningJobResource extends Model
{
    protected $fillable = [
        'provisioning_job_id', 'virtual_machine_id', 'resource_key', 'provider',
        'resource_type', 'name', 'resource_id', 'phase', 'status',
        'created_by_job', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'created_by_job' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function job()
    {
        return $this->belongsTo(ProvisioningJob::class, 'provisioning_job_id');
    }

    public function virtualMachine()
    {
        return $this->belongsTo(VirtualMachine::class);
    }
}
