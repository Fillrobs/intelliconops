<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class KnowledgeEdge extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Knowledge edges are immutable projections of approved assertions.');
        });
    }

    public function assertion()
    {
        return $this->belongsTo(KnowledgeAssertion::class, 'knowledge_assertion_id');
    }

    public function subject()
    {
        return $this->belongsTo(KnowledgeConcept::class, 'subject_concept_id');
    }

    public function object()
    {
        return $this->belongsTo(KnowledgeConcept::class, 'object_concept_id');
    }
}
