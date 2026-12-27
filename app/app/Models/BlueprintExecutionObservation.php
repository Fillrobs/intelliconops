<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlueprintExecutionObservation extends Model
{
    protected $fillable = ['provisioning_job_id', 'blueprint_execution_decision_id', 'phase', 'verification_status', 'payload', 'payload_checksum', 'observed_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'observed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \RuntimeException('Execution observations are immutable.'));
        static::deleting(fn () => throw new \RuntimeException('Execution observations must be retained.'));
    }
}
