<?php

namespace App\Jobs\Middleware;

use App\Support\TraceContext;
use Illuminate\Support\Facades\Log;

class RestoreTraceContext
{
    public function handle(object $job, \Closure $next): void
    {
        $ctx = app(TraceContext::class);

        if (property_exists($job, 'traceContextPayload') && is_array($job->traceContextPayload)) {
            $restored = TraceContext::fromArray($job->traceContextPayload);
            $ctx->setTraceId($restored->traceId());
            $ctx->newSpan();
        } else {
            $ctx->setTraceId($ctx->traceId());
            $ctx->newSpan();
        }

        // Ensure queue job logs carry the trace context
        Log::shareContext($ctx->logContext());

        $next($job);
    }
}
