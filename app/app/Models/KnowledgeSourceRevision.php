<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class KnowledgeSourceRevision extends Model
{
    public const REVIEW_REQUIRED = 'review_required';

    public const APPROVED = 'approved';

    public const WITHDRAWN = 'withdrawn';

    public const SUPERSEDED = 'superseded';

    public const AUTHORITY_ADVISORY = 'advisory';

    public const AUTHORITY_MANDATORY = 'mandatory';

    public const AUTHORITY_PROHIBITED = 'prohibited';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
            'approved_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $revision): void {
            $immutable = [
                'automation_knowledge_source_id', 'revision', 'source_type', 'title',
                'category', 'provider', 'os_family', 'environment', 'resource_type',
                'data_classification', 'policy_authority', 'validator_key', 'tags', 'content', 'checksum',
                'owner_user_id', 'rbac_group_id', 'created_by',
            ];

            if ($revision->isDirty($immutable)) {
                throw new LogicException('Published knowledge revision content and scope are immutable. Create a new revision instead.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Knowledge revisions are permanent audit evidence and cannot be deleted. Archive the source instead.');
        });
    }

    /** @return BelongsTo<AutomationKnowledgeSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(AutomationKnowledgeSource::class, 'automation_knowledge_source_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<RbacGroup, $this> */
    public function rbacGroup(): BelongsTo
    {
        return $this->belongsTo(RbacGroup::class);
    }

    /** @return BelongsTo<KnowledgeSourceRevision, $this> */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    /** @return HasMany<KnowledgeChunk, $this> */
    public function chunks(): HasMany
    {
        return $this->hasMany(KnowledgeChunk::class, 'knowledge_source_revision_id');
    }
}
