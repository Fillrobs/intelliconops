from __future__ import annotations

import os
import re
import hashlib
import hmac
from pathlib import Path


_MODULE_KEY = re.compile(r"^[a-z][a-z0-9_-]*(/[a-z][a-z0-9_-]*){1,3}$")
_MODULE_VERSION = re.compile(r"^[0-9]+\.[0-9]+\.[0-9]+$")
_ALLOWED_FILE_NAMES = {".terraform.lock.hcl"}
_SOURCE_PATH = re.compile(r"^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$")
_MAX_SOURCE_BYTES = 512 * 1024
_MAX_SOURCE_FILES = 64


class ModuleCatalogError(ValueError):
    """Raised when a requested module is not in the worker-controlled catalog."""


class ModuleCatalog:
    """Read immutable OpenTofu configuration from the worker image only."""

    def __init__(self, root: Path | str | None = None) -> None:
        configured = root or os.getenv("INTELLICONOPS_IAC_MODULE_ROOT", "/workspace/iac/modules")
        self.root = Path(configured).expanduser().resolve()

    def files(self, module_key: str, module_version: str, expected_checksum: str | None = None) -> dict[str, str]:
        if not _MODULE_KEY.fullmatch(module_key):
            raise ModuleCatalogError("Invalid OpenTofu module key.")
        if not _MODULE_VERSION.fullmatch(module_version):
            raise ModuleCatalogError("Invalid OpenTofu module version.")

        selected = self.root / module_key / module_version
        module = selected.resolve()
        if not module.is_relative_to(self.root) or not module.is_dir():
            raise ModuleCatalogError("OpenTofu module is not available in the controlled catalog.")
        if selected != module:
            raise ModuleCatalogError("OpenTofu module must not resolve through a symbolic link.")

        files: dict[str, str] = {}
        total_bytes = 0
        for candidate in sorted(module.rglob("*")):
            if not candidate.is_file() or candidate.is_symlink():
                continue
            if candidate.name not in _ALLOWED_FILE_NAMES and not (
                candidate.name.endswith(".tf") or candidate.name.endswith(".tf.json")
            ):
                continue
            resolved = candidate.resolve()
            if not resolved.is_relative_to(module):
                raise ModuleCatalogError("OpenTofu module file escaped the controlled catalog.")
            name = candidate.relative_to(module).as_posix()
            if not _SOURCE_PATH.fullmatch(name) or len(files) >= _MAX_SOURCE_FILES:
                raise ModuleCatalogError("OpenTofu module source exceeds the controlled file contract.")
            with candidate.open("rb") as source:
                content = source.read(_MAX_SOURCE_BYTES - total_bytes + 1)
            total_bytes += len(content)
            if total_bytes > _MAX_SOURCE_BYTES:
                raise ModuleCatalogError("OpenTofu module source exceeds the controlled size limit.")
            files[name] = content.decode("utf-8")

        if not files:
            raise ModuleCatalogError("OpenTofu module contains no configuration files.")
        if expected_checksum is not None and not hmac.compare_digest(source_manifest(files)["checksum"], expected_checksum):
            raise ModuleCatalogError("OpenTofu module source differs from the reviewed checksum.")
        return files


def source_manifest(files: dict[str, str]) -> dict:
    """Hash sorted relative paths and SHA-256 of their exact UTF-8 bytes."""
    entries = [
        {"path": name, "sha256": hashlib.sha256(content.encode("utf-8")).hexdigest(), "content": content}
        for name, content in sorted(files.items())
    ]
    manifest = "".join(f"{entry['path']}\0{entry['sha256']}\n" for entry in entries)
    return {"algorithm": "sha256-path-file-v1", "checksum": hashlib.sha256(manifest.encode("utf-8")).hexdigest(), "files": entries}
