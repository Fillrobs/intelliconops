from typing import Any, Iterable


def _value(value: Any) -> str:
    return str(getattr(value, "value", value) or "")


def _capabilities(sku: Any) -> dict[str, str]:
    return {
        capability.name: capability.value
        for capability in (getattr(sku, "capabilities", None) or [])
        if getattr(capability, "name", None) and getattr(capability, "value", None)
    }


def available_vm_sizes(skus: Iterable[Any], location: str, zone: str | None = None) -> list[dict[str, Any]]:
    """Normalise Azure VM SKUs that are usable at a subscription placement."""
    target_location = location.casefold()
    options: list[dict[str, Any]] = []

    for sku in skus:
        if _value(getattr(sku, "resource_type", "")).casefold() != "virtualmachines":
            continue

        name = getattr(sku, "name", None)
        locations = {_value(item).casefold() for item in (getattr(sku, "locations", None) or [])}
        if not name or target_location not in locations:
            continue

        location_info = next(
            (
                item
                for item in (getattr(sku, "location_info", None) or [])
                if _value(getattr(item, "location", "")).casefold() == target_location
            ),
            None,
        )
        supported_zones = {
            _value(item)
            for item in (getattr(location_info, "zones", None) or [])
            if _value(item)
        }
        restricted_zones: set[str] = set()
        location_restricted = False

        for restriction in getattr(sku, "restrictions", None) or []:
            restriction_type = _value(getattr(restriction, "type", "")).casefold()
            info = getattr(restriction, "restriction_info", None)
            values = getattr(restriction, "values", None)
            if values is None:
                values = getattr(restriction, "values_property", None)
            restricted_locations = {
                _value(item).casefold()
                for item in [
                    *(values or []),
                    *(getattr(info, "locations", None) or []),
                ]
            }

            if restriction_type == "location" and target_location in restricted_locations:
                location_restricted = True
            if restriction_type == "zone" and (
                not restricted_locations or target_location in restricted_locations
            ):
                restricted_zones.update(
                    _value(item)
                    for item in (getattr(info, "zones", None) or [])
                    if _value(item)
                )

        if location_restricted:
            continue
        if zone and (zone in restricted_zones or (supported_zones and zone not in supported_zones)):
            continue

        capabilities = _capabilities(sku)
        options.append({
            "name": name,
            "family": getattr(sku, "family", None),
            "vcpus": _number(capabilities.get("vCPUs")),
            "memory_gb": _number(capabilities.get("MemoryGB")),
            "zones": sorted(supported_zones - restricted_zones),
        })

    return sorted(options, key=lambda item: item["name"].casefold())


def _number(value: str | None) -> int | float | None:
    if value is None:
        return None
    number = float(value)
    return int(number) if number.is_integer() else number
