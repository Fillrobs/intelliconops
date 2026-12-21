from __future__ import annotations

import hashlib
import os
from pathlib import Path

from cryptography.hazmat.primitives.ciphers.aead import AESGCM


class ArtifactStore:
    """Encrypt security-sensitive OpenTofu artifacts inside private run directories."""

    _MAGIC = b"IOPSIAC1"

    def __init__(self, key: str | None = None) -> None:
        configured = key or os.getenv("INTELLICONOPS_IAC_ARTIFACT_KEY", "")
        if len(configured) < 16:
            raise ValueError("INTELLICONOPS_IAC_ARTIFACT_KEY must contain at least 16 characters.")
        self._cipher = AESGCM(hashlib.sha256(configured.encode("utf-8")).digest())

    def encrypt(self, source: bytes, destination: Path, reference: str) -> str:
        destination = destination.resolve()
        destination.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        nonce = os.urandom(12)
        encrypted = self._cipher.encrypt(nonce, source, reference.encode("utf-8"))
        temporary = destination.with_name(f".{destination.name}.{os.getpid()}.tmp")
        try:
            temporary.write_bytes(self._MAGIC + nonce + encrypted)
            temporary.chmod(0o600)
            os.replace(temporary, destination)
            destination.chmod(0o600)
        finally:
            temporary.unlink(missing_ok=True)
        return reference

    def decrypt(self, source: Path, reference: str) -> bytes:
        payload = source.read_bytes()
        if not payload.startswith(self._MAGIC) or len(payload) < len(self._MAGIC) + 13:
            raise ValueError("Invalid encrypted IaC artifact.")
        offset = len(self._MAGIC)
        nonce = payload[offset : offset + 12]
        return self._cipher.decrypt(nonce, payload[offset + 12 :], reference.encode("utf-8"))
