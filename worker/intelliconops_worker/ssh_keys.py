import os
import subprocess
from pathlib import Path
from typing import Any


def _key_paths() -> tuple[Path, Path]:
    private_value = os.getenv("ANSIBLE_PRIVATE_KEY_FILE", "").strip()
    if not private_value:
        raise ValueError("ANSIBLE_PRIVATE_KEY_FILE is not configured on the worker.")

    private_key = Path(private_value)
    public_value = os.getenv("AZURE_ADMIN_SSH_PUBLIC_KEY_FILE", "").strip()
    public_key = Path(public_value) if public_value else Path(f"{private_key}.pub")
    return private_key, public_key


def _fingerprint(public_key: Path) -> str:
    result = subprocess.run(
        ["ssh-keygen", "-lf", str(public_key)],
        check=True,
        capture_output=True,
        text=True,
        timeout=10,
    )
    fields = result.stdout.strip().split()
    return fields[1] if len(fields) > 1 else result.stdout.strip()


def automation_ssh_key_status() -> dict[str, Any]:
    try:
        private_key, public_key = _key_paths()
    except ValueError as exception:
        return {"configured": False, "fingerprint": None, "message": str(exception)}

    if not private_key.is_file() or not public_key.is_file():
        return {
            "configured": False,
            "fingerprint": None,
            "message": "No persistent automation SSH keypair has been provisioned.",
        }

    return {
        "configured": True,
        "fingerprint": _fingerprint(public_key),
        "message": "Automation SSH keypair is ready.",
    }


def ensure_automation_ssh_key() -> dict[str, Any]:
    private_key, public_key = _key_paths()
    private_key.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    private_key.parent.chmod(0o700)

    if not private_key.exists():
        subprocess.run(
            [
                "ssh-keygen", "-q", "-t", "ed25519", "-N", "",
                "-C", "intelliconops-automation", "-f", str(private_key),
            ],
            check=True,
            capture_output=True,
            text=True,
            timeout=30,
        )
    elif not public_key.exists():
        result = subprocess.run(
            ["ssh-keygen", "-y", "-f", str(private_key)],
            check=True,
            capture_output=True,
            text=True,
            timeout=10,
        )
        public_key.write_text(f"{result.stdout.strip()} intelliconops-automation\n", encoding="utf-8")

    private_key.chmod(0o600)
    public_key.chmod(0o644)
    return automation_ssh_key_status()


def azure_admin_public_key() -> str:
    _, public_key = _key_paths()
    if public_key.is_file():
        return public_key.read_text(encoding="utf-8").strip()

    fallback = os.getenv("AZURE_ADMIN_SSH_PUBLIC_KEY", "").strip()
    if fallback:
        return fallback

    raise ValueError("Provision the automation SSH keypair before creating Azure VMs.")
