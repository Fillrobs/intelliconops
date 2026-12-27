<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlueprintExecutionDecision extends Model
{
    protected $fillable = ['provisioning_job_id', 'blueprint_version_id', 'actor_id', 'actor_snapshot', 'bundle_checksum', 'request_checksum', 'decision', 'comment', 'expires_at'];

    protected function casts(): array
    {
        return ['actor_snapshot' => 'array', 'expires_at' => 'datetime'];
    }

    public function effectiveExpiry(): \Illuminate\Support\Carbon
    {
        return $this->expires_at ?? $this->created_at->copy()->addMinutes(max(1, (int) config('governance.release_ttl_minutes')));
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \RuntimeException('Blueprint execution decisions are immutable.'));
        static::deleting(fn () => throw new \RuntimeException('Blueprint execution decisions must be retained.'));
    }

    public function actor()
    {
        return $this->belongsTo(User::class);
    }
}
