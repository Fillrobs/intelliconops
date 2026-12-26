#!/usr/bin/env python3
"""Check repository-local links in tracked Markdown files."""

from __future__ import annotations

import re
import subprocess
import sys
from dataclasses import dataclass
from pathlib import Path
from urllib.parse import unquote, urlsplit


REPOSITORY_ROOT = Path(__file__).resolve().parent.parent
EXCLUDED_DIRECTORIES = {
    ".venv",
    "build",
    "dist",
    "node_modules",
    "site",
    "target",
    "vendor",
    "venv",
}
FENCE_PATTERN = re.compile(r"^ {0,3}(`{3,}|~{3,})")
REFERENCE_PATTERN = re.compile(
    r"^ {0,3}\[(?!\^)[^]]+\]:\s*(?:<([^>]+)>|([^\s]+))",
    re.MULTILINE,
)
MARKDOWN_ESCAPE_PATTERN = re.compile(r"\\([!\"#$%&'()*+,./:;<=>?@\[\\\]^_`{|}~-])")


@dataclass(frozen=True)
class Link:
    destination: str
    line: int


def tracked_markdown_files(repository_root: Path) -> list[Path]:
    """Return tracked Markdown files, excluding dependency and generated trees."""
    result = subprocess.run(
        ["git", "-C", str(repository_root), "ls-files", "-z", "--", "*.md"],
        check=True,
        capture_output=True,
    )
    paths = [Path(value.decode()) for value in result.stdout.split(b"\0") if value]
    return sorted(
        path
        for path in paths
        if not EXCLUDED_DIRECTORIES.intersection(path.parts)
    )


def without_code_blocks(markdown: str) -> str:
    """Blank fenced and indented code while retaining source line numbers."""
    output: list[str] = []
    fence_character: str | None = None
    fence_length = 0
    in_indented_block = False
    previous_line_blank = True

    for line in markdown.splitlines(keepends=True):
        content = line.rstrip("\r\n")
        newline = line[len(content) :]
        fence_match = FENCE_PATTERN.match(content)

        if fence_character is not None:
            stripped = content.lstrip(" ")
            if (
                len(content) - len(stripped) <= 3
                and stripped.startswith(fence_character * fence_length)
                and not stripped.strip(fence_character).strip()
            ):
                fence_character = None
            output.append(newline)
            previous_line_blank = not content.strip()
            continue

        if fence_match:
            marker = fence_match.group(1)
            fence_character = marker[0]
            fence_length = len(marker)
            output.append(newline)
            previous_line_blank = False
            continue

        is_indented = line.startswith("    ") or line.startswith("\t")
        if is_indented and (in_indented_block or previous_line_blank):
            in_indented_block = True
            output.append(newline)
            previous_line_blank = False
            continue

        if in_indented_block and not content.strip():
            output.append(newline)
            previous_line_blank = True
            continue

        in_indented_block = False
        output.append(blank_inline_code(content) + newline)
        previous_line_blank = not content.strip()

    return "".join(output)


def blank_inline_code(line: str) -> str:
    """Blank inline code spans so link-like examples are not interpreted as links."""
    output = list(line)
    index = 0
    while index < len(line):
        if line[index] != "`":
            index += 1
            continue
        end_of_marker = index
        while end_of_marker < len(line) and line[end_of_marker] == "`":
            end_of_marker += 1
        marker = line[index:end_of_marker]
        closing = line.find(marker, end_of_marker)
        if closing == -1:
            index = end_of_marker
            continue
        for position in range(index, closing + len(marker)):
            output[position] = " "
        index = closing + len(marker)
    return "".join(output)


def markdown_links(markdown: str) -> list[Link]:
    """Extract inline-link and reference-definition destinations."""
    markdown = without_code_blocks(markdown)
    links = [
        Link(match.group(1) or match.group(2), markdown.count("\n", 0, match.start()) + 1)
        for match in REFERENCE_PATTERN.finditer(markdown)
    ]

    index = 0
    while True:
        opening = markdown.find("](", index)
        if opening == -1:
            break
        if not has_link_label(markdown, opening):
            index = opening + 2
            continue
        destination_start = opening + 2
        while destination_start < len(markdown) and markdown[destination_start] in " \t\n":
            destination_start += 1
        destination, end = parse_destination(markdown, destination_start)
        if destination is not None:
            links.append(Link(destination, markdown.count("\n", 0, opening) + 1))
        index = max(end, opening + 2)

    return links


def has_link_label(markdown: str, closing_bracket: int) -> bool:
    """Return whether a closing bracket belongs to a Markdown link label."""
    nested_brackets = 0
    index = closing_bracket - 1
    while index >= 0 and markdown[index] != "\n":
        character = markdown[index]
        if character == "]" and not is_escaped(markdown, index):
            nested_brackets += 1
        elif character == "[" and not is_escaped(markdown, index):
            if nested_brackets == 0:
                return True
            nested_brackets -= 1
        index -= 1
    return False


def is_escaped(markdown: str, index: int) -> bool:
    """Return whether the character at index has an odd backslash prefix."""
    backslashes = 0
    index -= 1
    while index >= 0 and markdown[index] == "\\":
        backslashes += 1
        index -= 1
    return backslashes % 2 == 1


def parse_destination(markdown: str, start: int) -> tuple[str | None, int]:
    """Parse the destination portion of an inline Markdown link."""
    if start >= len(markdown):
        return None, start
    if markdown[start] == "<":
        closing = markdown.find(">", start + 1)
        if closing == -1:
            return None, start + 1
        return markdown[start + 1 : closing], closing + 1

    depth = 0
    escaped = False
    index = start
    while index < len(markdown):
        character = markdown[index]
        if escaped:
            escaped = False
        elif character == "\\":
            escaped = True
        elif character == "(":
            depth += 1
        elif character == ")":
            if depth == 0:
                return markdown[start:index], index + 1
            depth -= 1
        elif character.isspace() and depth == 0:
            return markdown[start:index], index + 1
        index += 1
    return None, index


def local_path(destination: str) -> Path | None:
    """Convert a relative repository-local destination into a decoded path."""
    destination = MARKDOWN_ESCAPE_PATTERN.sub(r"\1", destination.strip())
    if not destination or destination.startswith(("#", "/", "//")):
        return None
    parsed = urlsplit(destination)
    if parsed.scheme or parsed.netloc:
        return None
    return Path(unquote(parsed.path)) if parsed.path else None


def broken_links(repository_root: Path, markdown_files: list[Path]) -> list[str]:
    """Return human-readable errors for links whose local target does not exist."""
    failures: list[str] = []
    resolved_root = repository_root.resolve()
    for markdown_file in markdown_files:
        source = repository_root / markdown_file
        markdown = source.read_text(encoding="utf-8")
        for link in markdown_links(markdown):
            target_path = local_path(link.destination)
            if target_path is None:
                continue
            target = (source.parent / target_path).resolve()
            try:
                target.relative_to(resolved_root)
            except ValueError:
                failures.append(
                    f"{markdown_file}:{link.line}: target leaves repository: {link.destination}"
                )
                continue
            if not target.exists():
                failures.append(
                    f"{markdown_file}:{link.line}: missing target: {link.destination}"
                )
    return failures


def main() -> int:
    markdown_files = tracked_markdown_files(REPOSITORY_ROOT)
    failures = broken_links(REPOSITORY_ROOT, markdown_files)
    if failures:
        print("Broken repository-local Markdown links:", file=sys.stderr)
        for failure in failures:
            print(f"  {failure}", file=sys.stderr)
        return 1
    print(f"Checked {len(markdown_files)} tracked Markdown files; all local links resolve.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
