<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class KnowledgeAssertion extends Model
{
    public const PROPOSED = 'proposed';

    public const APPROVED = 'approved';

    public const WITHDRAWN = 'withdrawn';

    public const SUPERSEDED = 'superseded';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'confidence' => 'float',
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
            'approved_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $assertion): void {
            $immutable = [
                'subject_concept_id', 'predicate', 'object_concept_id', 'object_literal',
                'origin', 'origin_version', 'ontology_version', 'confidence',
                'source_revision_id', 'rbac_group_id', 'checksum', 'created_by',
            ];

            if ($assertion->isDirty($immutable)) {
                throw new LogicException('Assertion triple, provenance, and scope are immutable. Propose a new assertion instead.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Ontology assertions cannot be deleted. Withdraw the assertion instead.');
        });
    }

    public function subject()
    {
        return $this->belongsTo(KnowledgeConcept::class, 'subject_concept_id');
    }

    public function object()
    {
        return $this->belongsTo(KnowledgeConcept::class, 'object_concept_id');
    }

    public function sourceRevision()
    {
        return $this->belongsTo(KnowledgeSourceRevision::class, 'source_revision_id');
    }

    public function rbacGroup()
    {
        return $this->belongsTo(RbacGroup::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function edge()
    {
        return $this->hasOne(KnowledgeEdge::class);
    }

    public function supersededBy()
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }
}
