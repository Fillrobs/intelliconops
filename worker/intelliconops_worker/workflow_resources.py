from typing import Any


class ResourceLedger:
    """In-memory, per-request ledger of provider resources touched by a workflow."""

    def __init__(self, provider: str) -> None:
        self.provider = provider
        self._resources: dict[str, dict[str, Any]] = {}

    def record(
        self,
        resource_type: str,
        name: str,
        resource_id: str | None,
        phase: str,
        status: str,
        created_by_job: bool,
        metadata: dict[str, Any] | None = None,
    ) -> None:
        key = f"{resource_type}:{resource_id or name}".casefold()
        previous = self._resources.get(key, {})
        self._resources[key] = {
            "provider": self.provider,
            "resource_type": resource_type,
            "name": name,
            "resource_id": resource_id,
            "phase": phase,
            "status": status,
            "created_by_job": bool(previous.get("created_by_job")) or created_by_job,
            "metadata": metadata or previous.get("metadata") or {},
        }

    def snapshot(self) -> list[dict[str, Any]]:
        return list(self._resources.values())
