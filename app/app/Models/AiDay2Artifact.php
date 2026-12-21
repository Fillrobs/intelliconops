<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiDay2Artifact extends Model
{
    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'ai_day2_operation_id', 'vm_id', 'owner_user_id', 'kind', 'schema_version',
        'disk', 'storage_key', 'display_name', 'mime_type', 'size_bytes', 'sha256',
        'metadata_json', 'collected_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'schema_version' => 'integer',
            'size_bytes' => 'integer',
            'metadata_json' => 'array',
            'collected_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(AiDay2Operation::class, 'ai_day2_operation_id');
    }

    public function virtualMachine(): BelongsTo
    {
        return $this->belongsTo(VirtualMachine::class, 'vm_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }
}
