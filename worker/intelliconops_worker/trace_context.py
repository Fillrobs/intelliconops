"""Thread-local trace context propagated from the upstream Laravel caller."""

from __future__ import annotations

import contextvars
import uuid

# contextvars work correctly with async FastAPI handlers and thread pools
_trace_id: contextvars.ContextVar[str | None] = contextvars.ContextVar("trace_id", default=None)
_span_id: contextvars.ContextVar[str | None] = contextvars.ContextVar("span_id", default=None)


def set_trace_context(trace_id: str | None, span_id: str | None) -> None:
    """Store the incoming trace context for the current request."""
    if trace_id:
        _trace_id.set(trace_id)
    else:
        _trace_id.set(str(uuid.uuid4()))

    if span_id:
        _span_id.set(span_id)
    else:
        _span_id.set(str(uuid.uuid4()))


def get_trace_id() -> str:
    """Return the current trace id (generates one if not set)."""
    tid = _trace_id.get()
    if tid is None:
        tid = str(uuid.uuid4())
        _trace_id.set(tid)
    return tid


def get_span_id() -> str:
    """Return the current span id (generates one if not set)."""
    sid = _span_id.get()
    if sid is None:
        sid = str(uuid.uuid4())
        _span_id.set(sid)
    return sid


def short_trace_id() -> str:
    """Return a display-safe 12-char segment of the trace id."""
    return get_trace_id().replace("-", "")[:12]


def short_span_id() -> str:
    """Return a display-safe 12-char segment of the span id."""
    return get_span_id().replace("-", "")[:12]


def log_context() -> dict[str, str]:
    """Return key-value pairs suitable for inclusion in structured log output."""
    return {
        "trace_id": short_trace_id(),
        "span_id": short_span_id(),
    }


def response_headers() -> dict[str, str]:
    """Return trace headers to include in the HTTP response."""
    return {
        "X-Trace-Id": get_trace_id(),
        "X-Span-Id": get_span_id(),
    }
