<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Holds the current distributed trace context for a single request/queue-job lifetime.
 *
 * Bound as a singleton in the container.  The middleware (HTTP) and job
 * middleware (queue) are responsible for seeding the trace-id into this
 * object at the start of each unit of work.
 */
class TraceContext
{
    private ?string $traceId = null;

    /** Derive a display-safe 12-char segment from the full trace id. */
    private ?string $shortTraceId = null;

    /** Per-unit-of-work span id (new UUID for each HTTP request or queue job). */
    private ?string $spanId = null;

    /** Derive a display-safe 12-char segment from the span id. */
    private ?string $shortSpanId = null;

    /**
     * Set (or overwrite) the trace id for the current context.
     *
     * Typically called once at the start of a request or job from a value
     * received in an incoming header or generated fresh.
     */
    public function setTraceId(string $traceId): void
    {
        $this->traceId = $traceId;
        $this->shortTraceId = substr(str_replace('-', '', $traceId), 0, 12);
    }

    /**
     * Return the current trace id.
     *
     * If none has been set a fresh UUIDv4 is generated and stored.
     */
    public function traceId(): string
    {
        if ($this->traceId === null) {
            $this->setTraceId((string) Str::uuid());
        }

        return $this->traceId;
    }

    /**
     * Return a short (12-char), display-safe segment of the trace id.
     */
    public function shortTraceId(): string
    {
        if ($this->shortTraceId === null) {
            $this->traceId(); // ensure generated
        }

        return $this->shortTraceId;
    }

    /**
     * Set a new span id for the current unit of work.
     */
    public function newSpan(): void
    {
        $this->spanId = (string) Str::uuid();
        $this->shortSpanId = substr(str_replace('-', '', $this->spanId), 0, 12);
    }

    /**
     * Return the current span id (generates one if not set).
     */
    public function spanId(): string
    {
        if ($this->spanId === null) {
            $this->newSpan();
        }

        return $this->spanId;
    }

    /**
     * Return a short (12-char) span id.
     */
    public function shortSpanId(): string
    {
        if ($this->shortSpanId === null) {
            $this->spanId();
        }

        return $this->shortSpanId;
    }

    /**
     * HTTP headers to forward to downstream services (Python worker).
     */
    public function propagationHeaders(): array
    {
        return [
            'X-Trace-Id' => $this->traceId(),
            'X-Span-Id' => $this->spanId(),
        ];
    }

    /**
     * Key-value pairs suitable for inclusion in a structured log context.
     */
    public function logContext(): array
    {
        return [
            'trace_id' => $this->shortTraceId(),
            'span_id' => $this->shortSpanId(),
        ];
    }

    /**
     * Serialise the context so it can be embedded into a queue job payload.
     */
    public function toArray(): array
    {
        return [
            'trace_id' => $this->traceId(),
            'span_id' => $this->spanId(),
        ];
    }

    /**
     * Restore the context from a queue job payload.
     */
    public static function fromArray(array $data): self
    {
        $ctx = new self;
        if (isset($data['trace_id'])) {
            $ctx->setTraceId($data['trace_id']);
        }
        if (isset($data['span_id'])) {
            $ctx->spanId = $data['span_id'];
            $ctx->shortSpanId = substr(str_replace('-', '', $data['span_id']), 0, 12);
        } else {
            $ctx->newSpan();
        }

        return $ctx;
    }
}
