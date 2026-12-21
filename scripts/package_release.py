#!/usr/bin/env python3
"""Build a deterministic Linux AMD64 IntelliconOps Compose bundle."""

from __future__ import annotations

import argparse
import gzip
import hashlib
import io
import json
import re
import subprocess
import tarfile
import tempfile
from pathlib import Path


SEMVER_PATTERN = re.compile(r"^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$")
COMMIT_PATTERN = re.compile(r"^[0-9a-f]{40,64}$")
IMAGE_PATTERN = re.compile(
    r"^[a-z0-9.-]+(?::[0-9]+)?/[a-z0-9._/-]+@sha256:[0-9a-f]{64}$"
)
PUBLIC_FILES = (
    "README.md",
    "LICENSE",
    "NOTICE",
    "THIRD_PARTY_NOTICES.md",
    "compose.yaml",
    "compose.aws-credentials.yaml",
    "compose.wireguard.yaml",
    "release.env.example",
)
PUBLIC_TREES = ("IntelliconOpsDOCS",)


def sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def write_checksums(root: Path) -> None:
    lines = []
    for path in sorted(root.rglob("*")):
        if path.is_file() and path.name != "SHA256SUMS":
            lines.append(f"{sha256(path)}  {path.relative_to(root).as_posix()}")
    (root / "SHA256SUMS").write_text("\n".join(lines) + "\n", encoding="utf-8")


def run(repository: Path, command: list[str]) -> str:
    result = subprocess.run(
        command,
        cwd=repository,
        check=False,
        capture_output=True,
        text=True,
    )
    if result.returncode != 0:
        detail = result.stderr.strip() or result.stdout.strip()
        raise SystemExit(detail or f"Command failed: {' '.join(command)}")
    return result.stdout


def verify_source_commit(repository: Path, source_commit: str) -> str:
    resolved_head = run(repository, ["git", "rev-parse", "HEAD"]).strip()
    resolved_source = run(
        repository,
        ["git", "rev-parse", "--verify", f"{source_commit}^{{commit}}"],
    ).strip()
    if resolved_source != resolved_head:
        raise SystemExit("Source commit must resolve to the checked-out HEAD.")
    if source_commit != resolved_head:
        raise SystemExit(f"Source commit must be the full HEAD SHA: {resolved_head}")
    if run(
        repository,
        ["git", "status", "--porcelain", "--untracked-files=all"],
    ).strip():
        raise SystemExit("Release source worktree must be clean.")
    return resolved_head


def export_source(
    repository: Path,
    source_commit: str,
    destination: Path,
    paths: tuple[str, ...],
) -> None:
    archived = subprocess.run(
        ["git", "archive", "--format=tar", source_commit, "--", *paths],
        cwd=repository,
        check=False,
        capture_output=True,
    )
    if archived.returncode != 0:
        detail = archived.stderr.decode("utf-8", errors="replace").strip()
        raise SystemExit(detail or "Unable to export the source commit.")
    with tarfile.open(fileobj=io.BytesIO(archived.stdout), mode="r:") as archive:
        archive.extractall(destination, filter="data")


def supports_linux_amd64(metadata: dict[str, object]) -> bool:
    manifest = metadata.get("manifest")
    if isinstance(manifest, dict):
        manifests = manifest.get("manifests")
        if isinstance(manifests, list):
            return any(
                isinstance(item, dict)
                and isinstance(item.get("platform"), dict)
                and item["platform"].get("os") == "linux"
                and item["platform"].get("architecture") == "amd64"
                for item in manifests
            )

    image = metadata.get("image")
    return (
        isinstance(image, dict)
        and image.get("os") == "linux"
        and image.get("architecture") == "amd64"
    )


def verify_image_architecture(repository: Path, label: str, image: str) -> None:
    output = run(
        repository,
        ["docker", "buildx", "imagetools", "inspect", image, "--format", "{{json .}}"],
    )
    try:
        metadata = json.loads(output)
    except json.JSONDecodeError as error:
        raise SystemExit(f"Unable to inspect {label} image manifest: {error}") from error
    if not supports_linux_amd64(metadata):
        raise SystemExit(f"{label} image does not provide a linux/amd64 manifest.")


def make_archive(source: Path, destination: Path, top_level: str) -> None:
    with destination.open("wb") as raw:
        with gzip.GzipFile(fileobj=raw, mode="wb", mtime=0) as compressed:
            with tarfile.open(fileobj=compressed, mode="w") as archive:
                paths = sorted(
                    source.rglob("*"),
                    key=lambda path: path.as_posix(),
                )
                for path in paths:
                    relative = path.relative_to(source).as_posix()
                    info = archive.gettarinfo(str(path), f"{top_level}/{relative}")
                    info.uid = 0
                    info.gid = 0
                    info.uname = "root"
                    info.gname = "root"
                    info.mtime = 0
                    if path.is_dir():
                        info.mode = 0o755
                        archive.addfile(info)
                    else:
                        info.mode = 0o644
                        with path.open("rb") as content:
                            archive.addfile(info, content)


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser()
    parser.add_argument("--version", required=True)
    parser.add_argument("--source-commit", required=True)
    parser.add_argument("--app-image", required=True)
    parser.add_argument("--web-image", required=True)
    parser.add_argument("--worker-image", required=True)
    parser.add_argument("--database-image", required=True)
    parser.add_argument("--redis-image", required=True)
    parser.add_argument("--output-dir", default="dist")
    return parser.parse_args()


def main() -> int:
    args = parse_args()
    repository = Path(__file__).resolve().parent.parent

    if not SEMVER_PATTERN.fullmatch(args.version):
        raise SystemExit("Version must be a semantic version.")
    if not COMMIT_PATTERN.fullmatch(args.source_commit):
        raise SystemExit("Source commit must be a full hexadecimal Git SHA.")
    source_commit = verify_source_commit(repository, args.source_commit.lower())
    images = (
        ("app", args.app_image),
        ("web", args.web_image),
        ("worker", args.worker_image),
        ("database", args.database_image),
        ("redis", args.redis_image),
    )
    for label, image in images:
        if not IMAGE_PATTERN.fullmatch(image):
            raise SystemExit(f"{label} image must be a digest-pinned registry reference.")
        verify_image_architecture(repository, label, image)

    top_level = f"intelliconops-{args.version}-linux-amd64"
    output_dir = repository / args.output_dir
    output_dir.mkdir(parents=True, exist_ok=True)
    archive_path = output_dir / f"{top_level}.tar.gz"

    with tempfile.TemporaryDirectory(prefix="intelliconops-release-") as temporary:
        temporary_path = Path(temporary)
        exported = temporary_path / "source"
        exported.mkdir()
        export_source(
            repository,
            source_commit,
            exported,
            (*PUBLIC_FILES, *PUBLIC_TREES),
        )

        bundle = temporary_path / top_level
        bundle.mkdir()

        for relative in PUBLIC_FILES:
            source = exported / relative
            if not source.is_file():
                raise SystemExit(f"Required bundle input is missing: {relative}")
            bundle_path = bundle / relative
            bundle_path.parent.mkdir(parents=True, exist_ok=True)
            bundle_path.write_bytes(source.read_bytes())

        for relative in PUBLIC_TREES:
            source = exported / relative
            if not source.is_dir():
                raise SystemExit(f"Required bundle directory is missing: {relative}")
            destination = bundle / relative
            destination.mkdir()
            for source_path in sorted(source.rglob("*")):
                target = destination / source_path.relative_to(source)
                if source_path.is_dir():
                    target.mkdir(parents=True, exist_ok=True)
                else:
                    target.parent.mkdir(parents=True, exist_ok=True)
                    target.write_bytes(source_path.read_bytes())

        environment = (bundle / "release.env.example").read_text(encoding="utf-8")
        replacements = {
            "ghcr.io/fillrobs/intelliconops-candidate-app@sha256:REPLACE_WITH_VERIFIED_DIGEST": args.app_image,
            "ghcr.io/fillrobs/intelliconops-candidate-web@sha256:REPLACE_WITH_VERIFIED_DIGEST": args.web_image,
            "ghcr.io/fillrobs/intelliconops-candidate-worker@sha256:REPLACE_WITH_VERIFIED_DIGEST": args.worker_image,
            "pgvector/pgvector@sha256:REPLACE_WITH_VERIFIED_DIGEST": args.database_image,
            "docker.io/library/redis@sha256:REPLACE_WITH_VERIFIED_DIGEST": args.redis_image,
            "RELEASE_SHA=": f"RELEASE_SHA={source_commit}",
        }
        for old, new in replacements.items():
            if old not in environment:
                raise SystemExit(f"release.env.example does not contain expected placeholder: {old}")
            environment = environment.replace(old, new, 1)
        (bundle / "release.env.example").write_text(environment, encoding="utf-8")

        manifest = {
            "product": "IntelliconOps",
            "version": args.version,
            "architecture": "linux/amd64",
            "source_commit": source_commit,
            "images": {
                "app": args.app_image,
                "web": args.web_image,
                "worker": args.worker_image,
                "database": args.database_image,
                "redis": args.redis_image,
            },
            "sbom": {
                "format": "SPDX 2.3 JSON",
                "release_assets": [
                    "intelliconops-candidate-app.spdx.json",
                    "intelliconops-candidate-web.spdx.json",
                    "intelliconops-candidate-worker.spdx.json",
                    "postgres.spdx.json",
                    "redis.spdx.json",
                ],
            },
        }
        (bundle / "release-manifest.json").write_text(
            json.dumps(manifest, indent=2, sort_keys=True) + "\n",
            encoding="utf-8",
        )
        write_checksums(bundle)
        make_archive(bundle, archive_path, top_level)

    archive_checksum = f"{sha256(archive_path)}  {archive_path.name}\n"
    (archive_path.parent / f"{archive_path.name}.sha256").write_text(
        archive_checksum,
        encoding="utf-8",
    )
    print(archive_path)
    print(f"sha256={sha256(archive_path)}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
