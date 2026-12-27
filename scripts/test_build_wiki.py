import tempfile
import unittest
from pathlib import Path

from scripts.build_wiki import stage_manifest


class BuildWikiTest(unittest.TestCase):
    def test_stages_only_manifest_files_and_rewrites_notice_link(self) -> None:
        with tempfile.TemporaryDirectory() as temporary_directory:
            root = Path(temporary_directory)
            (root / "IntelliconOpsDOCS").mkdir()
            (root / "IntelliconOpsDOCS" / "README.md").write_text(
                "[Ownership and third-party notices](../THIRD_PARTY_NOTICES.md)\n",
                encoding="utf-8",
            )
            (root / "THIRD_PARTY_NOTICES.md").write_text(
                "# Notices\n", encoding="utf-8"
            )
            (root / "mkdocs.yml").write_text(
                "site_url: https://example.test/1.0.0-rc.1/\n", encoding="utf-8"
            )
            (root / "PRIVATE.md").write_text("secret\n", encoding="utf-8")

            manifest = {
                "software_version": "v1.0.0-rc.1",
                "docs_version": "1.0.0-rc.1",
                "files": [
                    ["IntelliconOpsDOCS/README.md", "index.md"],
                    ["THIRD_PARTY_NOTICES.md", "THIRD_PARTY_NOTICES.md"],
                ],
            }
            staged = root / ".wiki-build" / "docs"
            stage_manifest(manifest, root, staged)

            self.assertEqual(
                "[Ownership and third-party notices](THIRD_PARTY_NOTICES.md)\n",
                (staged / "index.md").read_text(encoding="utf-8"),
            )
            self.assertFalse((staged / "PRIVATE.md").exists())

    def test_rejects_an_unsafe_destination(self) -> None:
        with tempfile.TemporaryDirectory() as temporary_directory:
            root = Path(temporary_directory)
            (root / "SOURCE.md").write_text("text\n", encoding="utf-8")
            manifest = {
                "software_version": "v1.0.0-rc.1",
                "docs_version": "1.0.0-rc.1",
                "files": [["SOURCE.md", "../outside.md"]],
            }

            with self.assertRaisesRegex(ValueError, "Unsafe staged destination"):
                stage_manifest(manifest, root, root / "staged")


if __name__ == "__main__":
    unittest.main()
