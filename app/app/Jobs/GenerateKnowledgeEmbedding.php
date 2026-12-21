<?php

namespace App\Jobs;

use App\Services\Knowledge\Embedding\EmbeddingIndexingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class GenerateKnowledgeEmbedding implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $workItemId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->workItemId;
    }

    public function tries(): int
    {
        return max(1, (int) config('knowledge-embedding.worker.max_attempts', 3));
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        $seconds = max(1, (int) config('knowledge-embedding.worker.retry_backoff_seconds', 60));

        return [$seconds, $seconds * 2, $seconds * 4];
    }

    public function handle(EmbeddingIndexingService $service): void
    {
        $service->process($this->workItemId);
    }
}
