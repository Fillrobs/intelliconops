<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlueprintChangeDecision extends Model
{
    protected $fillable = ['blueprint_change_review_id', 'actor_id', 'actor_snapshot', 'decision', 'comment'];

    protected function casts(): array
    {
        return ['actor_snapshot' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \RuntimeException('Blueprint change decisions are immutable.'));
        static::deleting(fn () => throw new \RuntimeException('Blueprint change decisions must be retained.'));
    }
}
