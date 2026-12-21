<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** @property array<int, string>|null $heading_path */
class KnowledgeChunk extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'heading_path' => 'array',
            'token_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $chunk): void {
            if ($chunk->isDirty([
                'knowledge_source_revision_id', 'rbac_group_id', 'chunker_version',
                'ordinal', 'heading_path', 'content', 'token_count', 'checksum', 'search_text',
            ])) {
                throw new LogicException('Knowledge chunks are immutable. Publish a new chunker version instead.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Knowledge chunks are permanent citation evidence and cannot be deleted.');
        });
    }

    /** @return BelongsTo<KnowledgeSourceRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSourceRevision::class, 'knowledge_source_revision_id');
    }

    /** @return BelongsTo<RbacGroup, $this> */
    public function rbacGroup(): BelongsTo
    {
        return $this->belongsTo(RbacGroup::class);
    }
}
