<?php

namespace App\Jobs;

use App\Jobs\Middleware\RestoreTraceContext;
use App\Models\AiDay2Operation;
use App\Services\AiDay2Service;
use App\Support\TraceContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ExecuteAnsibleStudioOperation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 960;

    public int $uniqueFor = 960;

    public array $traceContextPayload = [];

    public function __construct(public string $operationId)
    {
        $this->traceContextPayload = app(TraceContext::class)->toArray();
    }

    public function uniqueId(): string
    {
        return "ansible-studio:{$this->operationId}";
    }

    public function middleware(): array
    {
        return [new RestoreTraceContext];
    }

    public function handle(AiDay2Service $service): void
    {
        $service->execute(AiDay2Operation::findOrFail($this->operationId));
    }

    public function failed(?Throwable $exception): void
    {
        AiDay2Operation::whereKey($this->operationId)->update([
            'status' => 'failed',
            'completed_at' => now(),
            'error_message' => $exception?->getMessage() ?: 'The queued Ansible Studio operation failed unexpectedly.',
        ]);
    }
}
