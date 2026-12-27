<?php

namespace App\Models;

use App\Enums\JobStatus;
use Illuminate\Database\Eloquent\Model;

class ProvisioningJob extends Model
{
    protected $fillable = [
        'virtual_machine_id', 'requested_by', 'approved_by', 'action', 'status',
        'idempotency_key', 'request', 'result', 'error', 'provider_error_code', 'provider_request_id',
        'provider_correlation_id', 'provider_error', 'attempts', 'approved_at', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => JobStatus::class,
            'request' => 'array',
            'result' => 'array',
            'provider_error' => 'array',
            'approved_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function virtualMachine()
    {
        return $this->belongsTo(VirtualMachine::class)->withTrashed();
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function events()
    {
        return $this->hasMany(ProvisioningJobEvent::class);
    }

    public function resources()
    {
        return $this->hasMany(ProvisioningJobResource::class);
    }

    public function requestSnapshot()
    {
        return $this->hasOne(RequestSnapshot::class, 'provisioning_job_id');
    }

    public function executionDecision()
    {
        return $this->hasOne(BlueprintExecutionDecision::class);
    }

    public function executionObservations()
    {
        return $this->hasMany(BlueprintExecutionObservation::class)->orderBy('id');
    }

    public function workerExecutionGrants()
    {
        return $this->hasMany(WorkerExecutionGrant::class)->orderBy('created_at')->orderBy('id');
    }

    public function operationalDecisions()
    {
        return $this->hasMany(BlueprintOperationalDecision::class)->orderBy('id');
    }

    public function workflowRun()
    {
        return $this->hasOne(WorkflowRun::class, 'provisioning_job_id');
    }

    public function automationStepRun()
    {
        return $this->hasOne(AutomationStepRun::class);
    }

    public function automationStepAttempt()
    {
        return $this->hasOne(AutomationStepAttempt::class);
    }
}
