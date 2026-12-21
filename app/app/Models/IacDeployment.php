<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class IacDeployment extends Model
{
    use HasUuids;

    protected $fillable = [
        'cloud_account_id', 'blueprint_id', 'workflow_step_id', 'automation_run_id', 'name', 'description', 'execution_engine',
        'cloud_provider', 'module_key', 'module_version', 'state_backend_type',
        'state_backend_reference', 'status', 'working_directory_key', 'inputs',
        'configuration_hash', 'last_successful_run_id', 'created_by',
    ];

    protected function casts(): array
    {
        return ['inputs' => 'array'];
    }

    public function cloudAccount()
    {
        return $this->belongsTo(CloudAccount::class);
    }

    public function blueprint()
    {
        return $this->belongsTo(Blueprint::class);
    }

    public function workflowStep()
    {
        return $this->belongsTo(WorkflowStep::class);
    }

    public function automationRun()
    {
        return $this->belongsTo(AutomationRun::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function runs()
    {
        return $this->hasMany(IacRun::class)->latest();
    }

    public function latestRun()
    {
        return $this->hasOne(IacRun::class)
            ->latest('created_at')
            ->latest('id')
            ->limit(1);
    }

    public function resources()
    {
        return $this->hasMany(IacResource::class);
    }

    public function virtualMachine()
    {
        return $this->hasOne(VirtualMachine::class);
    }
}
