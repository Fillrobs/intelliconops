#!/usr/bin/env python3
import argparse
import hashlib
import json
import shutil
import subprocess
import sys
from datetime import UTC, datetime
from pathlib import Path, PurePosixPath


REPOSITORY_ROOT = Path(__file__).resolve().parents[1]
MANIFEST_PATH = REPOSITORY_ROOT / "wiki" / "public-files.json"
STAGING_ROOT = REPOSITORY_ROOT / ".wiki-build" / "docs"


def load_manifest(path: Path) -> dict:
    with path.open(encoding="utf-8") as stream:
        manifest = json.load(stream)

    required = {"software_version", "software_commit", "docs_version", "files"}
    missing = required.difference(manifest)
    if missing:
        raise ValueError(f"Manifest is missing: {', '.join(sorted(missing))}")
    if not manifest["files"]:
        raise ValueError("Manifest must include at least one public file")
    return manifest


def resolve_destination(destination: str) -> PurePosixPath:
    path = PurePosixPath(destination)
    if path.is_absolute() or ".." in path.parts:
        raise ValueError(f"Unsafe staged destination: {destination}")
    return path


def stage_manifest(manifest: dict, repository_root: Path, staging_root: Path) -> None:
    if staging_root.exists():
        shutil.rmtree(staging_root)
    staging_root.mkdir(parents=True)

    destinations: set[PurePosixPath] = set()
    for item in manifest["files"]:
        if not isinstance(item, list) or len(item) != 2:
            raise ValueError("Manifest entries must be [source, destination] pairs")
        source_name, destination_name = item
        source = repository_root / source_name
        destination = resolve_destination(destination_name)
        if destination in destinations:
            raise ValueError(f"Duplicate staged destination: {destination}")
        destinations.add(destination)
        if not source.is_file():
            raise FileNotFoundError(f"Manifest source does not exist: {source_name}")

        staged = staging_root.joinpath(*destination.parts)
        staged.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(source, staged)

    index = staging_root / "index.md"
    content = index.read_text(encoding="utf-8")
    content = content.replace(
        "[Ownership and third-party notices](../THIRD_PARTY_NOTICES.md)",
        "[Ownership and third-party notices](THIRD_PARTY_NOTICES.md)",
    )
    index.write_text(content, encoding="utf-8")

    config = repository_root / "mkdocs.yml"
    if not config.is_file():
        raise FileNotFoundError("mkdocs.yml is required for the wiki build")
    config_text = config.read_text(encoding="utf-8")
    expected_path = f"/{manifest['docs_version']}/"
    if expected_path not in config_text:
        raise ValueError(
            f"mkdocs.yml site_url must include manifest version path {expected_path}"
        )


def resolve_docs_commit(repository_root: Path) -> str:
    result = subprocess.run(
        ["git", "rev-parse", "HEAD"],
        cwd=repository_root,
        check=False,
        capture_output=True,
        text=True,
    )
    return result.stdout.strip() if result.returncode == 0 else "unrecorded-build-input"


def write_release_manifest(
    manifest: dict, repository_root: Path, staging_root: Path, docs_commit: str
) -> None:
    requirements = repository_root / "requirements-docs.txt"
    release_manifest = {
        "software_version": manifest["software_version"],
        "software_commit": manifest["software_commit"],
        "documentation_version": manifest["docs_version"],
        "documentation_commit": docs_commit,
        "documentation_dependencies_sha256": hashlib.sha256(
            requirements.read_bytes()
        ).hexdigest(),
        "built_at_utc": datetime.now(UTC).isoformat(),
    }
    (staging_root / "release-manifest.json").write_text(
        json.dumps(release_manifest, indent=2) + "\n",
        encoding="utf-8",
    )


def run_build(command: list[str]) -> None:
    subprocess.run(command, cwd=REPOSITORY_ROOT, check=True)


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument(
        "--serve",
        action="store_true",
        help="Stage the approved source and run the MkDocs development server.",
    )
    parser.add_argument(
        "--site-dir",
        type=Path,
        default=REPOSITORY_ROOT / "site",
        help="Generated static-site output directory.",
    )
    parser.add_argument(
        "--docs-commit",
        help="Documentation commit recorded in the public release manifest.",
    )
    args = parser.parse_args()

    manifest = load_manifest(MANIFEST_PATH)
    stage_manifest(manifest, REPOSITORY_ROOT, STAGING_ROOT)
    write_release_manifest(
        manifest,
        REPOSITORY_ROOT,
        STAGING_ROOT,
        args.docs_commit or resolve_docs_commit(REPOSITORY_ROOT),
    )

    if args.serve:
        run_build(
            [
                sys.executable,
                "-m",
                "mkdocs",
                "serve",
                "--strict",
                "--dev-addr",
                "127.0.0.1:8000",
            ]
        )
        return
    run_build(
        [
            sys.executable,
            "-m",
            "mkdocs",
            "build",
            "--strict",
            "--site-dir",
            str(args.site_dir),
        ]
    )


if __name__ == "__main__":
    main()
