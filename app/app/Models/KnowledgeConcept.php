<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class KnowledgeConcept extends Model
{
    public const PROPOSED = 'proposed';

    public const APPROVED = 'approved';

    public const DEPRECATED = 'deprecated';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'deprecated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $concept): void {
            $immutable = [
                'key', 'concept_type', 'origin', 'origin_version', 'ontology_version',
                'source_revision_id', 'rbac_group_id', 'created_by',
            ];

            if ($concept->isDirty($immutable)) {
                throw new LogicException('Concept identity, origin, and scope are immutable. Propose a new concept instead.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Ontology concepts cannot be deleted. Deprecate the concept instead.');
        });
    }

    /** @return HasMany<KnowledgeConceptAlias, $this> */
    public function aliases(): HasMany
    {
        return $this->hasMany(KnowledgeConceptAlias::class);
    }

    /** @return BelongsTo<KnowledgeSourceRevision, $this> */
    public function sourceRevision(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSourceRevision::class, 'source_revision_id');
    }

    /** @return BelongsTo<RbacGroup, $this> */
    public function rbacGroup(): BelongsTo
    {
        return $this->belongsTo(RbacGroup::class);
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

    /** @return BelongsTo<KnowledgeConcept, $this> */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }
}
