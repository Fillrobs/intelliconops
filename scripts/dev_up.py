#!/usr/bin/env python3
"""Start the development stack without losing or silently changing its database."""

from __future__ import annotations

import argparse
import os
import re
import subprocess
import sys
from dataclasses import dataclass
from pathlib import Path


DEFAULT_DATABASE_VOLUME = "intelliconops-dev_postgres_data"
DATABASE_VOLUME_ENV = "POSTGRES_VOLUME_NAME"
VOLUME_NAME_PATTERN = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_.-]*$")


class DatabaseSelectionError(RuntimeError):
    """Raised when choosing a database volume would be unsafe or ambiguous."""


@dataclass(frozen=True)
class DatabaseSelection:
    name: str
    exists: bool
    source: str


def read_env_value(path: Path, key: str) -> str | None:
    """Read one dotenv value without evaluating shell syntax or other secrets."""
    if not path.is_file():
        return None

    for raw_line in path.read_text(encoding="utf-8").splitlines():
        line = raw_line.strip()
        if not line or line.startswith("#"):
            continue
        if line.startswith("export "):
            line = line.removeprefix("export ").lstrip()
        name, separator, value = line.partition("=")
        if separator and name.strip() == key:
            value = value.strip()
            if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
                value = value[1:-1]
            return value or None
    return None


def validate_volume_name(name: str) -> str:
    if not VOLUME_NAME_PATTERN.fullmatch(name):
        raise DatabaseSelectionError(
            f"Invalid Docker volume name {name!r}. Use letters, digits, '.', '_' or '-'."
        )
    return name


def is_intelliconops_database_volume(name: str) -> bool:
    lowered = name.lower()
    non_development_markers = ("staging", "production", "prod")
    return (
        lowered.startswith("intelliconops")
        and lowered.endswith("_postgres_data")
        and not any(marker in lowered for marker in non_development_markers)
    )


def select_database_volume(
    *,
    explicit: str | None,
    configured: str | None,
    available: set[str],
) -> DatabaseSelection:
    """Choose a stable volume, refusing to guess when legacy choices conflict."""
    if explicit:
        name = validate_volume_name(explicit)
        return DatabaseSelection(name, name in available, "command line")

    if configured and configured != DEFAULT_DATABASE_VOLUME:
        name = validate_volume_name(configured)
        return DatabaseSelection(name, name in available, DATABASE_VOLUME_ENV)

    if DEFAULT_DATABASE_VOLUME in available:
        return DatabaseSelection(DEFAULT_DATABASE_VOLUME, True, "stable default")

    candidates = sorted(filter(is_intelliconops_database_volume, available))
    if len(candidates) == 1:
        return DatabaseSelection(candidates[0], True, "automatic discovery")
    if len(candidates) > 1:
        choices = "\n  - ".join(candidates)
        raise DatabaseSelectionError(
            "Several existing IntelliconOps database volumes were found; refusing to "
            "guess. Re-run with --database-volume NAME or set "
            f"{DATABASE_VOLUME_ENV} in .env:\n  - {choices}"
        )

    return DatabaseSelection(DEFAULT_DATABASE_VOLUME, False, "new database")


def run(
    command: list[str],
    *,
    cwd: Path,
    environment: dict[str, str] | None = None,
    capture_output: bool = False,
) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        command,
        cwd=cwd,
        env=environment,
        check=True,
        text=True,
        capture_output=capture_output,
    )


def docker_volumes(repository: Path) -> set[str]:
    result = run(
        ["docker", "volume", "ls", "--format", "{{.Name}}"],
        cwd=repository,
        capture_output=True,
    )
    return {line.strip() for line in result.stdout.splitlines() if line.strip()}


def running_volume_users(repository: Path, volume: str) -> list[str]:
    result = run(
        [
            "docker",
            "ps",
            "--filter",
            f"volume={volume}",
            "--format",
            "{{.Names}}",
        ],
        cwd=repository,
        capture_output=True,
    )
    return [line.strip() for line in result.stdout.splitlines() if line.strip()]


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description=(
            "Start IntelliconOps development safely, reusing an existing database "
            "or initialising and seeding a new one."
        )
    )
    parser.add_argument(
        "--database-volume",
        metavar="NAME",
        help=f"use this Docker volume (or set {DATABASE_VOLUME_ENV} in .env)",
    )
    parser.add_argument(
        "--build",
        action="store_true",
        help="force Compose to rebuild images before starting",
    )
    seed_group = parser.add_mutually_exclusive_group()
    seed_group.add_argument(
        "--seed",
        action="store_true",
        help="run the demo seeder even when the selected volume already exists",
    )
    seed_group.add_argument(
        "--no-seed",
        action="store_true",
        help="do not seed a newly created database",
    )
    return parser.parse_args()


def main() -> int:
    args = parse_args()
    repository = Path(__file__).resolve().parent.parent
    dotenv = repository / ".env"
    configured = os.environ.get(DATABASE_VOLUME_ENV) or read_env_value(
        dotenv, DATABASE_VOLUME_ENV
    )

    try:
        selection = select_database_volume(
            explicit=args.database_volume,
            configured=configured,
            available=docker_volumes(repository),
        )
    except (DatabaseSelectionError, subprocess.CalledProcessError) as error:
        print(f"ERROR: {error}", file=sys.stderr)
        return 2

    users = running_volume_users(repository, selection.name) if selection.exists else []
    unexpected_users = [name for name in users if name != "intelliconops-dev-db-1"]
    if unexpected_users:
        print(
            "ERROR: The selected database volume is attached to another running "
            f"container: {', '.join(unexpected_users)}",
            file=sys.stderr,
        )
        return 2

    should_seed = args.seed or (not selection.exists and not args.no_seed)
    seed_password = os.environ.get("SEED_PASSWORD") or read_env_value(
        dotenv, "SEED_PASSWORD"
    )
    if should_seed and not seed_password:
        print(
            "ERROR: A new development database needs SEED_PASSWORD in .env before "
            "the demo accounts can be created. Set it and run this command again, "
            "or pass --no-seed for a schema-only database.",
            file=sys.stderr,
        )
        return 2

    environment = os.environ.copy()
    environment[DATABASE_VOLUME_ENV] = selection.name
    compose = ["docker", "compose", "-f", str(repository / "compose.dev.yaml")]

    print(
        f"Database volume: {selection.name} "
        f"({'existing' if selection.exists else 'new'}, {selection.source})"
    )
    try:
        run([*compose, "config", "--quiet"], cwd=repository, environment=environment)
        up = [*compose, "up", "-d", "--wait", "--wait-timeout", "180"]
        if args.build:
            up.append("--build")
        run(up, cwd=repository, environment=environment)
        if should_seed:
            print("Initialising demo accounts and test data...")
            run(
                [*compose, "exec", "-T", "app", "php", "artisan", "db:seed", "--force"],
                cwd=repository,
                environment=environment,
            )
    except subprocess.CalledProcessError as error:
        print(f"ERROR: command failed with exit code {error.returncode}", file=sys.stderr)
        if not selection.exists:
            print(
                "The new volume was retained. After correcting the problem, re-run "
                "with --seed to complete initialisation.",
                file=sys.stderr,
            )
        return error.returncode or 1

    print("IntelliconOps is ready. Future starts reuse this volume without rebuilding.")
    if args.database_volume and not configured:
        print(
            f"To make this choice permanent, add {DATABASE_VOLUME_ENV}={selection.name} "
            "to .env."
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
