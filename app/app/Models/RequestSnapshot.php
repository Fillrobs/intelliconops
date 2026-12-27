<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RequestSnapshot extends Model
{
    protected $fillable = [
        'provisioning_job_id', 'virtual_machine_id', 'blueprint_id',
        'blueprint_version', 'request_params', 'output_schema', 'workflow_definition', 'workflow_checksum', 'effective_policy',
        'approval_required', 'requested_by', 'blueprint_version_id', 'bundle_checksum',
    ];

    protected function casts(): array
    {
        return [
            'request_params' => 'array',
            'output_schema' => 'array',
            'workflow_definition' => 'array',
            'effective_policy' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \RuntimeException('Request snapshots are immutable.'));
        static::deleting(fn () => throw new \RuntimeException('Request snapshots must be retained.'));
    }

    public function job()
    {
        return $this->belongsTo(ProvisioningJob::class, 'provisioning_job_id');
    }

    public function blueprint()
    {
        return $this->belongsTo(Blueprint::class);
    }

    public function blueprintVersion()
    {
        return $this->belongsTo(BlueprintVersion::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function virtualMachine()
    {
        return $this->belongsTo(VirtualMachine::class);
    }
}
