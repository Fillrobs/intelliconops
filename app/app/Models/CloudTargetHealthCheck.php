<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CloudTargetHealthCheck extends Model
{
    public $timestamps = false;

    protected $fillable = ['cloud_target_id', 'status', 'message', 'latency_ms', 'details', 'checked_at'];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    public function target()
    {
        return $this->belongsTo(CloudTarget::class, 'cloud_target_id');
    }
}
