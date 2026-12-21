<?php

namespace App\Http\Middleware;

use App\Support\TraceContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class InjectTraceContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $ctx = app(TraceContext::class);

        $incoming = $request->header('X-Trace-Id');

        if ($incoming && preg_match('/^[a-f0-9\-]{36}$/i', $incoming)) {
            $ctx->setTraceId(strtolower($incoming));
        } else {
            $ctx->setTraceId((string) Str::uuid());
        }

        $ctx->newSpan();

        // Inject trace context into every subsequent log line
        Log::shareContext($ctx->logContext());

        $response = $next($request);

        $response->headers->set('X-Trace-Id', $ctx->traceId());
        $response->headers->set('X-Span-Id', $ctx->spanId());

        return $response;
    }
}
