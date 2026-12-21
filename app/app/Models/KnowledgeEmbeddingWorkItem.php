<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KnowledgeEmbeddingWorkItem extends Model
{
    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const READY = 'ready';

    public const BLOCKED = 'blocked';

    public const RETRYABLE_FAILURE = 'retryable_failure';

    public const TERMINAL_FAILURE = 'terminal_failure';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'lease_expires_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<KnowledgeChunk, $this> */
    public function chunk(): BelongsTo
    {
        return $this->belongsTo(KnowledgeChunk::class, 'knowledge_chunk_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
