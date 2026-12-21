import fnmatch
import re
from typing import Any, Iterable


SUBNET_ID_PATTERN = re.compile(
    r"^/subscriptions/(?P<subscription>[^/]+)/resourceGroups/(?P<resource_group>[^/]+)/"
    r"providers/Microsoft\.Network/virtualNetworks/(?P<vnet>[^/]+)/subnets/(?P<subnet>[^/]+)$",
    re.IGNORECASE,
)


def parse_image_urn(image: str) -> tuple[str, str, str, str]:
    parts = image.split(":")
    if len(parts) != 4 or any(not part.strip() for part in parts):
        raise ValueError("Image must use publisher:offer:sku:version format.")
    return tuple(part.strip() for part in parts)  # type: ignore[return-value]


def parse_subnet_id(subnet_id: str) -> dict[str, str]:
    match = SUBNET_ID_PATTERN.fullmatch(subnet_id.strip())
    if not match:
        raise ValueError("Subnet must be a complete Azure subnet resource ID.")
    return match.groupdict()


def capability_map(sku: Any) -> dict[str, str]:
    return {
        str(item.name): str(item.value)
        for item in (getattr(sku, "capabilities", None) or [])
        if getattr(item, "name", None) and getattr(item, "value", None) is not None
    }


def quota_evidence(usages: Iterable[Any], family: str | None, required_vcpus: int) -> dict[str, Any]:
    records = {
        str(getattr(getattr(item, "name", None), "value", "")).casefold(): item
        for item in usages
    }
    regional = next(
        (records[key] for key in ("cores", "total regional vcpus") if key in records),
        None,
    )
    family_usage = records.get((family or "").casefold())

    def normalise(item: Any) -> dict[str, int] | None:
        if item is None:
            return None
        current = int(getattr(item, "current_value", 0) or 0)
        limit = int(getattr(item, "limit", 0) or 0)
        return {"current": current, "limit": limit, "available": max(0, limit - current)}

    regional_values = normalise(regional)
    family_values = normalise(family_usage)
    passes = bool(regional_values and regional_values["available"] >= required_vcpus)
    if family:
        passes = passes and bool(family_values and family_values["available"] >= required_vcpus)
    return {
        "passes": passes,
        "required_vcpus": required_vcpus,
        "family": family,
        "regional": regional_values,
        "family_quota": family_values,
    }


def outbound_access_evidence(subnet: Any, public_ip: bool) -> tuple[str, str, dict[str, Any]]:
    nat_gateway = getattr(subnet, "nat_gateway", None)
    nat_gateway_id = getattr(nat_gateway, "id", None)
    default_outbound_access = getattr(subnet, "default_outbound_access", None)
    details = {
        "public_ip_requested": public_ip,
        "nat_gateway_id": nat_gateway_id,
        "default_outbound_access": default_outbound_access,
    }
    if public_ip:
        return "pass", "The VM will use its requested public IP for explicit outbound connectivity.", details
    if nat_gateway_id:
        return "pass", "The subnet NAT Gateway provides explicit outbound connectivity for private VMs.", details
    if default_outbound_access is False:
        return (
            "fail",
            "Private subnet has no outbound path. Provision and associate a NAT Gateway from the cloud account connectivity page.",
            details,
        )
    return (
        "warning",
        "The subnet relies on Azure default outbound access. Configure a NAT Gateway for reliable explicit outbound connectivity.",
        details,
    )


def actions_allowed(permissions: Iterable[Any], required_actions: Iterable[str]) -> tuple[bool, list[str]]:
    permission_sets = list(permissions)

    def matches(pattern: str, action: str) -> bool:
        return fnmatch.fnmatchcase(action.casefold(), pattern.casefold())

    missing = []
    for action in required_actions:
        allowed = any(
            any(matches(pattern, action) for pattern in (getattr(permission, "actions", None) or []))
            and not any(matches(pattern, action) for pattern in (getattr(permission, "not_actions", None) or []))
            for permission in permission_sets
        )
        if not allowed:
            missing.append(action)
    return not missing, missing
