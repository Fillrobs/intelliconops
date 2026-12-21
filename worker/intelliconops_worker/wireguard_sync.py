#!/usr/bin/env python3
"""Update WireGuard tunnel endpoints with pre-queried router public IPs.

Called from startup.sh.  Reads one JSON object per tunnel from stdin
and, for any tunnel whose router IP has changed since the config was
written, updates /etc/wireguard/<iface>.conf and restarts the interface.

Input format (stdin, one object per line):

  {"iface": "wg0", "label": "Azure", "new_ip": "203.0.113.144", "port": 51820}
"""

from __future__ import annotations

import json
import re
import subprocess
import sys
from pathlib import Path

WG_DIR = Path("/etc/wireguard")
ENDPOINT_RE = re.compile(r"^Endpoint\s*=\s*([^:]+):(\d+)\s*$", re.MULTILINE)


def log(msg: str) -> None:
    print(f"   {msg}", flush=True)


def current_endpoint(iface: str) -> tuple[str | None, str | None]:
    """Return (ip, port) from the Peer Endpoint line, or (None, None)."""
    conf_path = WG_DIR / f"{iface}.conf"
    if not conf_path.exists():
        return None, None
    text = conf_path.read_text()
    m = ENDPOINT_RE.search(text)
    if not m:
        return None, None
    return m.group(1), m.group(2)


def restart_wireguard(iface: str) -> bool:
    """Bring the WireGuard interface down and back up."""
    subprocess.run(
        ["wg-quick", "down", iface],
        capture_output=True, text=True, timeout=30,
    )
    result = subprocess.run(
        ["wg-quick", "up", iface],
        capture_output=True, text=True, timeout=30,
    )
    if result.returncode != 0:
        log(f"ERROR: wg-quick up {iface} failed: {result.stderr.strip()[:300]}")
        return False
    return True


def process_tunnel(spec: dict) -> bool:
    """Update the WireGuard config if the endpoint IP has changed.

    Returns True if the tunnel config was updated.
    """
    iface = spec.get("iface", "")
    label = spec.get("label", iface)
    new_ip = spec.get("new_ip", "")
    port = str(spec.get("port", 51820))

    if not iface or not new_ip:
        log(f"Skipping {label}: missing iface or new_ip.")
        return False

    conf_path = WG_DIR / f"{iface}.conf"
    if not conf_path.exists():
        log(f"Skipping {label} ({iface}): no config file.")
        return False

    old_ip, old_port = current_endpoint(iface)

    if old_ip == new_ip:
        log(f"{label} ({iface}): router IP unchanged ({new_ip}).")
        return False

    # Update the endpoint line in-place
    text = conf_path.read_text()
    if old_ip:
        old_endpoint = f"Endpoint = {old_ip}:{old_port}"
        new_endpoint = f"Endpoint = {new_ip}:{port}"
        text = text.replace(old_endpoint, new_endpoint)
    else:
        # No existing endpoint -- add one after the [Peer] section heading
        text = re.sub(
            r"(\[Peer\].*?\n)",
            rf"\1Endpoint = {new_ip}:{port}\n",
            text,
            count=1,
            flags=re.DOTALL,
        )

    conf_path.write_text(text)
    log(f"{label} ({iface}): endpoint updated {old_ip} -> {new_ip}.")

    if not restart_wireguard(iface):
        log(f"{label} ({iface}): WireGuard restart failed after IP update!")
        return True  # config was still updated

    log(f"{label} ({iface}): WireGuard restarted with new endpoint.")
    return True


def main() -> None:
    raw = sys.stdin.read().strip()
    if not raw:
        print("   No tunnel specs provided. Nothing to sync.", flush=True)
        return

    specs: list[dict] = []
    for line in raw.splitlines():
        line = line.strip()
        if not line:
            continue
        try:
            specs.append(json.loads(line))
        except json.JSONDecodeError:
            log(f"WARNING: skipping invalid JSON: {line[:80]}")

    if not specs:
        print("   No valid tunnel specs found.", flush=True)
        return

    updated = 0
    for spec in specs:
        try:
            if process_tunnel(spec):
                updated += 1
        except Exception as exc:
            log(f"ERROR processing {spec.get('iface', '?')}: {exc}")

    if updated > 0:
        print(f"   OK {updated} WireGuard tunnel(s) updated.", flush=True)
    else:
        print("   OK All WireGuard endpoints are up to date.", flush=True)


if __name__ == "__main__":
    main()
