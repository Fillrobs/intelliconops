from __future__ import annotations

from typing import Any


class PlanParserError(ValueError):
    """Raised when plan JSON cannot be represented safely."""


class PlanParser:
    _ACTIONS = {
        ("create",): "create",
        ("update",): "update",
        ("delete",): "delete",
        ("delete", "create"): "replace",
        ("create", "delete"): "replace",
        ("read",): "read",
        ("no-op",): "no-op",
    }
    _SENSITIVE_RESOURCE_MARKERS = (
        "iam",
        "policy",
        "role",
        "firewall",
        "security_group",
        "network_security",
    )

    def parse(self, payload: dict[str, Any]) -> dict[str, Any]:
        if not isinstance(payload, dict):
            raise PlanParserError("OpenTofu plan JSON must be an object.")

        summary = {"add": 0, "change": 0, "destroy": 0, "replace": 0}
        resources: list[dict[str, Any]] = []
        risk_reasons: list[str] = []
        risk_level = "low"

        for change in payload.get("resource_changes", []):
            if not isinstance(change, dict):
                continue
            action_values = change.get("change", {}).get("actions", [])
            action_tuple = tuple(str(value) for value in action_values)
            action = self._ACTIONS.get(action_tuple, "unknown")
            if action == "unknown":
                risk_level = self._higher(risk_level, "high")
                risk_reasons.append(f"Unknown action combination for {change.get('address', 'resource')}.")

            if action == "create":
                summary["add"] += 1
            elif action == "update":
                summary["change"] += 1
            elif action == "delete":
                summary["destroy"] += 1
            elif action == "replace":
                summary["replace"] += 1
                summary["add"] += 1
                summary["destroy"] += 1

            resource_type = str(change.get("type") or "unknown")
            if action in {"delete", "replace"}:
                risk_level = self._higher(risk_level, "critical")
                risk_reasons.append(f"{change.get('address', resource_type)} will be {action}d.")
            elif action == "update":
                risk_level = self._higher(risk_level, "medium")
            if any(marker in resource_type.lower() for marker in self._SENSITIVE_RESOURCE_MARKERS):
                risk_level = self._higher(risk_level, "high" if action in {"update", "delete", "replace"} else "medium")
                risk_reasons.append(f"{change.get('address', resource_type)} affects access or network policy.")

            before = change.get("change", {}).get("before")
            after = change.get("change", {}).get("after")
            resources.append(
                {
                    "address": str(change.get("address") or "unknown"),
                    "type": resource_type,
                    "action": action,
                    "provider": self._provider(change.get("provider_name"), resource_type),
                    "display_name": self._display_name(str(change.get("address") or resource_type)),
                    "key_changes": self._changed_keys(before, after),
                }
            )

        return {
            "summary": summary,
            "resources": resources,
            "risk": {
                "level": risk_level,
                "reasons": list(dict.fromkeys(risk_reasons)),
            },
        }

    @staticmethod
    def _changed_keys(before: Any, after: Any) -> list[str]:
        if not isinstance(before, dict) or not isinstance(after, dict):
            return []
        return sorted(key for key in before.keys() | after.keys() if before.get(key) != after.get(key))[:50]

    @staticmethod
    def _provider(provider_name: Any, resource_type: str) -> str:
        if isinstance(provider_name, str) and provider_name:
            return provider_name.rsplit("/", 1)[-1]
        return resource_type.split("_", 1)[0] if "_" in resource_type else "unknown"

    @staticmethod
    def _display_name(address: str) -> str:
        return address.rsplit(".", 1)[-1]

    @staticmethod
    def _higher(current: str, candidate: str) -> str:
        levels = {"low": 0, "medium": 1, "high": 2, "critical": 3}
        return candidate if levels[candidate] > levels[current] else current
