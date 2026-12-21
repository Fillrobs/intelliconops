<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BlueprintValidationRun extends Model
{
    use HasUuids;

    protected $fillable = [
        'uuid', 'blueprint_id', 'blueprint_revision', 'bundle_checksum', 'requested_by',
        'status', 'checks', 'worker_version', 'policy_version', 'error_code', 'error_message',
        'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'checks' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function blueprint()
    {
        return $this->belongsTo(Blueprint::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
