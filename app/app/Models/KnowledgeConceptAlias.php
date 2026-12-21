<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KnowledgeConceptAlias extends Model
{
    protected $guarded = [];

    public function concept()
    {
        return $this->belongsTo(KnowledgeConcept::class, 'knowledge_concept_id');
    }
}
