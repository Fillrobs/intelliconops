<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IacLock extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'iac_deployment_id';

    protected $keyType = 'string';

    protected $fillable = [
        'iac_deployment_id', 'iac_run_id', 'operation', 'locked_by', 'acquired_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return ['acquired_at' => 'datetime', 'expires_at' => 'datetime'];
    }
}
