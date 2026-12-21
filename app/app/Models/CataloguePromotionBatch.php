<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CataloguePromotionBatch extends Model
{
    protected $fillable = [
        'uuid', 'manifest_checksum', 'artifact_version', 'source_environment',
        'source_release_sha', 'status', 'summary', 'created_by', 'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'summary' => 'array',
            'artifact_version' => 'integer',
            'applied_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
