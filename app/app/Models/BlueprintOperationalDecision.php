<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlueprintOperationalDecision extends Model
{
    protected $fillable = ['provisioning_job_id', 'actor_id', 'actor_snapshot', 'subject_type', 'subject_reference', 'request_checksum', 'plan_hash', 'decision', 'comment'];

    protected function casts(): array
    {
        return ['actor_snapshot' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \RuntimeException('Operational decisions are immutable.'));
        static::deleting(fn () => throw new \RuntimeException('Operational decisions must be retained.'));
    }
}
