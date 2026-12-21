from __future__ import annotations

import subprocess
import tempfile
import unittest
from pathlib import Path

from package_release import (
    COMMIT_PATTERN,
    IMAGE_PATTERN,
    SEMVER_PATTERN,
    export_source,
    supports_linux_amd64,
    verify_source_commit,
)


class PackageReleaseValidationTest(unittest.TestCase):
    def test_accepts_semantic_version(self) -> None:
        self.assertIsNotNone(SEMVER_PATTERN.fullmatch("1.0.0-rc.1"))

    def test_rejects_path_like_version(self) -> None:
        self.assertIsNone(SEMVER_PATTERN.fullmatch("../../release"))

    def test_accepts_digest_pinned_image(self) -> None:
        image = "ghcr.io/fillrobs/intelliconops-candidate-app@sha256:" + "a" * 64
        self.assertIsNotNone(IMAGE_PATTERN.fullmatch(image))

    def test_accepts_only_full_source_commit(self) -> None:
        self.assertIsNotNone(COMMIT_PATTERN.fullmatch("a" * 40))
        self.assertIsNone(COMMIT_PATTERN.fullmatch("abc1234"))

    def test_rejects_floating_image_tag(self) -> None:
        self.assertIsNone(
            IMAGE_PATTERN.fullmatch(
                "ghcr.io/fillrobs/intelliconops-candidate-app:latest"
            )
        )

    def test_accepts_linux_amd64_index_manifest(self) -> None:
        self.assertTrue(
            supports_linux_amd64(
                {
                    "manifest": {
                        "manifests": [
                            {
                                "platform": {
                                    "os": "linux",
                                    "architecture": "arm64",
                                }
                            },
                            {
                                "platform": {
                                    "os": "linux",
                                    "architecture": "amd64",
                                }
                            },
                        ]
                    }
                }
            )
        )

    def test_accepts_linux_amd64_single_manifest(self) -> None:
        self.assertTrue(
            supports_linux_amd64(
                {
                    "manifest": {"mediaType": "application/vnd.oci.image.manifest.v1+json"},
                    "image": {"os": "linux", "architecture": "amd64"},
                }
            )
        )

    def test_rejects_wrong_platform_manifest(self) -> None:
        self.assertFalse(
            supports_linux_amd64(
                {
                    "manifest": {
                        "manifests": [
                            {
                                "platform": {
                                    "os": "linux",
                                    "architecture": "arm64",
                                }
                            }
                        ]
                    }
                }
            )
        )

    def test_exports_committed_content_from_dirty_repository(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            repository = Path(temporary)
            subprocess.run(["git", "init", "-q"], cwd=repository, check=True)
            subprocess.run(
                ["git", "config", "user.email", "release-test@example.test"],
                cwd=repository,
                check=True,
            )
            subprocess.run(
                ["git", "config", "user.name", "Release Test"],
                cwd=repository,
                check=True,
            )
            readme = repository / "README.md"
            readme.write_text("committed\n", encoding="utf-8")
            subprocess.run(["git", "add", "README.md"], cwd=repository, check=True)
            subprocess.run(
                ["git", "commit", "-qm", "fixture"],
                cwd=repository,
                check=True,
            )
            source_commit = subprocess.run(
                ["git", "rev-parse", "HEAD"],
                cwd=repository,
                check=True,
                capture_output=True,
                text=True,
            ).stdout.strip()
            readme.write_text("uncommitted\n", encoding="utf-8")

            exported = Path(temporary) / "exported"
            exported.mkdir()
            export_source(repository, source_commit, exported, ("README.md",))

            self.assertEqual(
                (exported / "README.md").read_text(encoding="utf-8"),
                "committed\n",
            )
            with self.assertRaisesRegex(SystemExit, "worktree must be clean"):
                verify_source_commit(repository, source_commit)


if __name__ == "__main__":
    unittest.main()
