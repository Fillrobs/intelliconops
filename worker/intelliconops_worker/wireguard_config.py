def normalize_client_config(config: str) -> str:
    """Remove server-only listener settings from a WireGuard client config."""
    normalized: list[str] = []
    in_interface = False

    for line in config.splitlines():
        stripped = line.strip()
        if stripped.startswith("[") and stripped.endswith("]"):
            in_interface = stripped.casefold() == "[interface]"

        if in_interface and stripped.casefold().startswith("listenport"):
            key, separator, _ = stripped.partition("=")
            if separator and key.strip().casefold() == "listenport":
                continue

        normalized.append(line)

    return "\n".join(normalized).rstrip() + "\n"
