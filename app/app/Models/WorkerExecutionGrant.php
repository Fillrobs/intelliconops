<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WorkerExecutionGrant extends Model
{
    use HasUuids;

    protected $fillable = ['id', 'provisioning_job_id', 'blueprint_version_id', 'blueprint_execution_decision_id', 'operation_key', 'endpoint', 'authority', 'body_checksum', 'claims', 'expires_at', 'consumed_at', 'response_received_at', 'response_status'];

    protected function casts(): array
    {
        return ['claims' => 'array', 'expires_at' => 'datetime', 'consumed_at' => 'datetime', 'response_received_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $grant): void {
            if (array_diff(array_keys($grant->getDirty()), ['consumed_at', 'response_received_at', 'response_status', 'updated_at']) !== []) {
                throw new \RuntimeException('An issued worker execution grant is immutable.');
            }
            if (($grant->isDirty('consumed_at') && $grant->getOriginal('consumed_at') !== null)
                || ($grant->isDirty(['response_received_at', 'response_status']) && $grant->getOriginal('response_received_at') !== null)) {
                throw new \RuntimeException('Worker grant consumption and response records are immutable.');
            }
        });
        static::deleting(fn () => throw new \RuntimeException('Worker execution grant history must be retained.'));
    }
}
