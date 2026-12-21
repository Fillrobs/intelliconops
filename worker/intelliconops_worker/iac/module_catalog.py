from __future__ import annotations

import os
import re
from pathlib import Path


_MODULE_KEY = re.compile(r"^[a-z][a-z0-9_-]*(/[a-z][a-z0-9_-]*){1,3}$")
_MODULE_VERSION = re.compile(r"^[0-9]+\.[0-9]+\.[0-9]+$")
_ALLOWED_FILE_NAMES = {".terraform.lock.hcl"}


class ModuleCatalogError(ValueError):
    """Raised when a requested module is not in the worker-controlled catalog."""


class ModuleCatalog:
    """Read immutable OpenTofu configuration from the worker image only."""

    def __init__(self, root: Path | str | None = None) -> None:
        configured = root or os.getenv("INTELLICONOPS_IAC_MODULE_ROOT", "/workspace/iac/modules")
        self.root = Path(configured).expanduser().resolve()

    def files(self, module_key: str, module_version: str) -> dict[str, str]:
        if not _MODULE_KEY.fullmatch(module_key):
            raise ModuleCatalogError("Invalid OpenTofu module key.")
        if not _MODULE_VERSION.fullmatch(module_version):
            raise ModuleCatalogError("Invalid OpenTofu module version.")

        module = (self.root / module_key / module_version).resolve()
        if not module.is_relative_to(self.root) or not module.is_dir():
            raise ModuleCatalogError("OpenTofu module is not available in the controlled catalog.")

        files: dict[str, str] = {}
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
            files[candidate.relative_to(module).as_posix()] = candidate.read_text(encoding="utf-8")

        if not files:
            raise ModuleCatalogError("OpenTofu module contains no configuration files.")
        return files
