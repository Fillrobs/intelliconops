<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class IacRun extends Model
{
    use HasUuids;

    protected $fillable = [
        'iac_deployment_id', 'source_plan_run_id', 'operation', 'status', 'approval_status',
        'started_by', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'started_at',
        'finished_at', 'exit_code', 'opentofu_version', 'configuration_hash',
        'plan_hash', 'add_count', 'change_count', 'destroy_count', 'replace_count',
        'risk_level', 'plan_expires_at',
        'error_code', 'error_summary', 'result', 'log_reference',
        'plan_json_reference', 'saved_plan_reference',
    ];

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'plan_expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    protected $hidden = ['log_reference', 'plan_json_reference', 'saved_plan_reference'];

    public function deployment()
    {
        return $this->belongsTo(IacDeployment::class, 'iac_deployment_id');
    }

    public function starter()
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function sourcePlan()
    {
        return $this->belongsTo(self::class, 'source_plan_run_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejecter()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
}
