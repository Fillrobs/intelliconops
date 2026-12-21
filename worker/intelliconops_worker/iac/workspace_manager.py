from __future__ import annotations

import json
import os
import re
import tempfile
from dataclasses import dataclass
from pathlib import Path, PurePosixPath
from typing import Mapping


_STABLE_ID = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$")


@dataclass(frozen=True)
class IacWorkspace:
    root: Path
    config: Path
    state: Path
    artifacts: Path
    runs: Path


class WorkspaceManager:
    """Create stable, private IaC workspaces from platform-owned identifiers."""

    def __init__(self, root: Path | str | None = None) -> None:
        configured_root = root or os.getenv("INTELLICONOPS_IAC_ROOT", "/var/lib/intelliconops/iac")
        self.root = Path(configured_root).expanduser().resolve()

    def prepare(self, tenant_id: str, deployment_id: str) -> IacWorkspace:
        tenant = self._stable_id(tenant_id, "tenant")
        deployment = self._stable_id(deployment_id, "deployment")
        deployment_root = (self.root / tenant / deployment).resolve()
        if not deployment_root.is_relative_to(self.root):
            raise ValueError("IaC workspace escaped its configured root.")

        paths = {
            "root": deployment_root,
            "config": deployment_root / "config",
            "state": deployment_root / "state",
            "artifacts": deployment_root / "artifacts",
            "runs": deployment_root / "runs",
        }
        for path in paths.values():
            path.mkdir(parents=True, exist_ok=True, mode=0o700)
            path.chmod(0o700)
        return IacWorkspace(**paths)

    def write_configuration(self, workspace: IacWorkspace, files: Mapping[str, str]) -> None:
        if not files:
            raise ValueError("At least one OpenTofu configuration file is required.")
        destinations = {
            self._configuration_path(workspace, relative_name): content
            for relative_name, content in files.items()
        }
        self._remove_stale_configuration(workspace, set(destinations))
        for destination, content in destinations.items():
            destination.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
            self._atomic_write(destination, content)

    def write_variables(self, workspace: IacWorkspace, variables: Mapping[str, object]) -> Path:
        destination = workspace.config / "intelliconops.auto.tfvars.json"
        payload = json.dumps(variables, sort_keys=True, separators=(",", ":")) + "\n"
        self._atomic_write(destination, payload)
        return destination

    def create_run_directory(self, workspace: IacWorkspace, run_id: str) -> Path:
        path = self._run_path(workspace, run_id)
        path.mkdir(mode=0o700)
        path.chmod(0o700)
        return path

    def existing_run_directory(self, workspace: IacWorkspace, run_id: str) -> Path:
        path = self._run_path(workspace, run_id)
        if not path.is_dir() or path.is_symlink():
            raise ValueError("IaC source run directory does not exist.")
        return path

    def _run_path(self, workspace: IacWorkspace, run_id: str) -> Path:
        run = self._stable_id(run_id, "run")
        path = (workspace.runs / run).resolve()
        if not path.is_relative_to(workspace.runs.resolve()):
            raise ValueError("IaC run directory escaped its workspace.")
        return path

    @staticmethod
    def _stable_id(value: str, label: str) -> str:
        if not _STABLE_ID.fullmatch(value):
            raise ValueError(f"Invalid {label} identifier.")
        return value

    @staticmethod
    def _configuration_path(workspace: IacWorkspace, relative_name: str) -> Path:
        relative = PurePosixPath(relative_name)
        if relative.is_absolute() or ".." in relative.parts or not relative.parts:
            raise ValueError("Invalid OpenTofu configuration path.")
        if relative.name != ".terraform.lock.hcl" and not (
            relative.name.endswith(".tf") or relative.name.endswith(".tf.json")
        ):
            raise ValueError("OpenTofu configuration files must end in .tf or .tf.json.")
        destination = (workspace.config / Path(*relative.parts)).resolve()
        if not destination.is_relative_to(workspace.config.resolve()):
            raise ValueError("OpenTofu configuration path escaped its workspace.")
        return destination

    @staticmethod
    def _atomic_write(destination: Path, content: str) -> None:
        if not isinstance(content, str):
            raise TypeError("OpenTofu configuration content must be text.")
        descriptor, temporary_name = tempfile.mkstemp(prefix=f".{destination.name}.", dir=destination.parent)
        temporary = Path(temporary_name)
        try:
            with os.fdopen(descriptor, "w", encoding="utf-8", newline="\n") as handle:
                handle.write(content)
                handle.flush()
                os.fsync(handle.fileno())
            temporary.chmod(0o600)
            os.replace(temporary, destination)
            destination.chmod(0o600)
        finally:
            temporary.unlink(missing_ok=True)

    @staticmethod
    def _remove_stale_configuration(workspace: IacWorkspace, desired: set[Path]) -> None:
        for candidate in workspace.config.rglob("*"):
            if not candidate.is_file() and not candidate.is_symlink():
                continue
            is_configuration = candidate.name.endswith(".tf") or candidate.name.endswith(".tf.json")
            if is_configuration and candidate.resolve() not in desired:
                candidate.unlink()
