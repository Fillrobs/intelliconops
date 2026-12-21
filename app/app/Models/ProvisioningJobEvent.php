<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProvisioningJobEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'provisioning_job_id', 'level', 'phase', 'message', 'progress', 'context', 'created_at',
    ];

    protected function casts(): array
    {
        return ['context' => 'array', 'created_at' => 'datetime'];
    }
}
