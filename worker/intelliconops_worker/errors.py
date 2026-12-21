from typing import Any


def provider_error(
    exception: Exception,
    provider: str = "azure",
    resources: list[dict[str, Any]] | None = None,
) -> dict[str, Any]:
    """Return a bounded, serialisable provider diagnostic without request secrets."""
    error = getattr(exception, "error", None)
    response = getattr(exception, "response", None)
    headers = getattr(response, "headers", None) or {}

    code = getattr(error, "code", None) or type(exception).__name__
    message = getattr(error, "message", None) or getattr(exception, "message", None) or str(exception)
    target = getattr(error, "target", None)
    status = getattr(exception, "status_code", None) or getattr(response, "status_code", None)

    return {
        "provider": provider,
        "code": str(code)[:255],
        "message": str(message)[:4000],
        "target": str(target)[:1000] if target else None,
        "http_status": int(status) if status is not None else None,
        "request_id": _header(headers, "x-ms-request-id", "request-id"),
        "correlation_id": _header(headers, "x-ms-correlation-request-id"),
        "client_request_id": _header(headers, "x-ms-client-request-id"),
        "details": [_error_detail(item) for item in (getattr(error, "details", None) or [])[:20]],
        "resources": resources or [],
    }


def _header(headers: Any, *names: str) -> str | None:
    for name in names:
        value = headers.get(name) if hasattr(headers, "get") else None
        if value:
            return str(value)[:255]
        for key, candidate in getattr(headers, "items", lambda: [])():
            if str(key).casefold() == name.casefold() and candidate:
                return str(candidate)[:255]
    return None


def _error_detail(error: Any) -> dict[str, str | None]:
    return {
        "code": str(getattr(error, "code", "Unknown"))[:255],
        "message": str(getattr(error, "message", ""))[:2000],
        "target": str(getattr(error, "target", ""))[:1000] or None,
    }
