#!/usr/bin/env python3
"""Tests for the tracked Markdown link checker."""

from __future__ import annotations

import subprocess
import tempfile
import unittest
from pathlib import Path

import check_markdown_links


class MarkdownLinksTest(unittest.TestCase):
    def test_lists_only_tracked_non_vendor_markdown(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            subprocess.run(["git", "init", "--quiet", root], check=True)
            (root / "README.md").touch()
            (root / "untracked.md").touch()
            (root / "vendor").mkdir()
            (root / "vendor" / "README.md").touch()
            subprocess.run(
                ["git", "-C", root, "add", "README.md", "vendor/README.md"],
                check=True,
            )

            self.assertEqual(
                check_markdown_links.tracked_markdown_files(root),
                [Path("README.md")],
            )

    def test_extracts_inline_and_reference_links(self) -> None:
        markdown = "[guide](docs/guide.md)\n[licence]: LICENSE\n[^note]: not a link\n"

        self.assertEqual(
            check_markdown_links.markdown_links(markdown),
            [
                check_markdown_links.Link("LICENSE", 2),
                check_markdown_links.Link("docs/guide.md", 1),
            ],
        )

    def test_ignores_links_in_code(self) -> None:
        markdown = """`[inline](missing.md)`

```markdown
[fenced](missing.md)
```

    [indented](missing.md)

[real](present.md)
"""

        self.assertEqual(
            check_markdown_links.markdown_links(markdown),
            [check_markdown_links.Link("present.md", 9)],
        )

    def test_ignores_link_like_text_without_a_valid_label(self) -> None:
        markdown = "plain](missing.md) and \\[escaped](missing.md)"

        self.assertEqual(check_markdown_links.markdown_links(markdown), [])

    def test_filters_non_relative_destinations(self) -> None:
        for destination in (
            "#section",
            "/site/path",
            "https://example.com/docs",
            "mailto:team@example.com",
        ):
            with self.subTest(destination=destination):
                self.assertIsNone(check_markdown_links.local_path(destination))

        self.assertEqual(
            check_markdown_links.local_path("docs/My%20Guide.md#start"),
            Path("docs/My Guide.md"),
        )

    def test_reports_missing_and_outside_targets(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "README.md").write_text(
                "[present](docs/guide.md) [missing](missing.md) [outside](../secret.md)",
                encoding="utf-8",
            )
            (root / "docs").mkdir()
            (root / "docs" / "guide.md").touch()

            self.assertEqual(
                check_markdown_links.broken_links(root, [Path("README.md")]),
                [
                    "README.md:1: missing target: missing.md",
                    "README.md:1: target leaves repository: ../secret.md",
                ],
            )


if __name__ == "__main__":
    unittest.main()
