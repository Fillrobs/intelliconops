from __future__ import annotations

from typing import Any


class StateParserError(ValueError):
    """Raised when OpenTofu state JSON cannot be safely projected."""


class StateParser:
    """Create a small, non-sensitive inventory projection from state JSON."""

    _ALLOWED_ATTRIBUTES = {
        "id",
        "name",
        "region",
        "location",
        "private_ip",
        "public_ip",
        "hostname",
        "network_id",
        "ami",
        "instance_type",
        "subnet_id",
        "vpc_security_group_ids",
        "availability_zone",
        "size",
        "resource_group_name",
        "network_interface_ids",
        "machine_type",
        "zone",
        "project",
        "self_link",
        "network_ip",
    }
    _ALLOWED_OUTPUTS = {
        "resource_id",
        "resource_name",
        "private_ip",
        "public_ip",
        "hostname",
        "network_id",
    }

    def parse_resources(self, payload: dict[str, Any], cloud_provider: str) -> list[dict[str, Any]]:
        if not isinstance(payload, dict):
            raise StateParserError("OpenTofu state JSON must be an object.")

        root = payload.get("values", {}).get("root_module")
        if root is None:
            return []
        if not isinstance(root, dict):
            raise StateParserError("OpenTofu state root module must be an object.")

        resources: list[dict[str, Any]] = []
        for resource in self._module_resources(root):
            if resource.get("mode", "managed") != "managed":
                continue
            address = str(resource.get("address") or "unknown")
            resource_type = str(resource.get("type") or "unknown")
            values = resource.get("values") if isinstance(resource.get("values"), dict) else {}
            sensitive = resource.get("sensitive_values") if isinstance(resource.get("sensitive_values"), dict) else {}
            attributes = {
                key: self._safe_value(values[key])
                for key in self._ALLOWED_ATTRIBUTES
                if key in values and not sensitive.get(key) and self._safe_value(values[key]) is not None
            }
            provider = self._provider(resource.get("provider_name"), resource_type)
            resources.append(
                {
                    "address": address,
                    "resource_type": resource_type,
                    "provider_name": provider,
                    "provider_resource_type": resource_type,
                    "external_id": attributes.get("id"),
                    "display_name": str(attributes.get("name") or address.rsplit(".", 1)[-1]),
                    "cloud_provider": cloud_provider,
                    "region": attributes.get("region") or attributes.get("location"),
                    "sanitized_attributes": attributes,
                    "sensitive_attributes_removed": bool(sensitive),
                }
            )
        return resources

    def parse_outputs(self, payload: dict[str, Any]) -> dict[str, Any]:
        if not isinstance(payload, dict):
            raise StateParserError("OpenTofu output JSON must be an object.")

        outputs: dict[str, Any] = {}
        for key in self._ALLOWED_OUTPUTS:
            output = payload.get(key)
            if not isinstance(output, dict) or output.get("sensitive", True):
                continue
            value = self._safe_value(output.get("value"))
            if value is None:
                continue
            # AWS and GCP modules can return empty strings for optional IPs;
            # PostgreSQL inet columns reject "" — coerce to None.
            if key in ('private_ip', 'public_ip') and isinstance(value, str) and value == '':
                continue
            outputs[key] = value
        return outputs

    def _module_resources(self, module: dict[str, Any]):
        for resource in module.get("resources", []):
            if isinstance(resource, dict):
                yield resource
        for child in module.get("child_modules", []):
            if isinstance(child, dict):
                yield from self._module_resources(child)

    @staticmethod
    def _provider(provider_name: Any, resource_type: str) -> str:
        if isinstance(provider_name, str) and provider_name:
            return provider_name.rsplit("/", 1)[-1]
        return resource_type.split("_", 1)[0] if "_" in resource_type else "unknown"

    @staticmethod
    def _safe_value(value: Any) -> Any | None:
        if isinstance(value, (str, int, float, bool)) or value is None:
            return value
        if isinstance(value, list) and len(value) <= 100 and all(
            isinstance(item, (str, int, float, bool)) or item is None for item in value
        ):
            return value
        return None
