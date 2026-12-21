<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property array<int, array<string, mixed>>|null $candidate_trace
 * @property array<int, array<string, mixed>>|null $selected_chunks
 * @property array<string, mixed>|null $retrieval_metadata
 */
class KnowledgeRetrievalEvent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'resolved_scope' => 'array',
            'candidate_trace' => 'array',
            'selected_chunks' => 'array',
            'retrieval_metadata' => 'array',
            'latency_ms' => 'decimal:3',
        ];
    }
}
