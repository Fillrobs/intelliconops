#!/usr/bin/env python3
"""Verify that every commit in a range has a matching DCO sign-off."""

from __future__ import annotations

import argparse
import re
import subprocess
import sys
from dataclasses import dataclass
from typing import Iterable


SIGN_OFF_PATTERN = re.compile(
    r"^Signed-off-by:\s*(?P<name>.+?)\s+<(?P<email>[^<>]+)>$",
    re.IGNORECASE,
)


@dataclass(frozen=True)
class Commit:
    revision: str
    author_name: str
    author_email: str
    message: str


def git(*args: str) -> str:
    return subprocess.run(
        ["git", *args],
        check=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        text=True,
    ).stdout


def commits_in_range(base: str, head: str) -> list[Commit]:
    revisions = [
        revision
        for revision in git(
            "rev-list",
            "--no-merges",
            f"{base}..{head}",
        ).splitlines()
        if revision
    ]
    commits: list[Commit] = []

    for revision in revisions:
        fields = git(
            "show",
            "-s",
            "--format=%an%x00%ae%x00%B",
            revision,
        ).split("\0", 2)
        if len(fields) != 3:
            raise ValueError(f"Unable to read author metadata for {revision}")
        commits.append(
            Commit(
                revision=revision,
                author_name=fields[0],
                author_email=fields[1],
                message=fields[2],
            )
        )

    return commits


def has_matching_sign_off(commit: Commit) -> bool:
    expected = (
        commit.author_name.casefold(),
        commit.author_email.casefold(),
    )
    for line in commit.message.splitlines():
        match = SIGN_OFF_PATTERN.fullmatch(line.strip())
        if match and (
            match.group("name").strip().casefold(),
            match.group("email").strip().casefold(),
        ) == expected:
            return True

    return False


def invalid_commits(commits: Iterable[Commit]) -> list[Commit]:
    return [commit for commit in commits if not has_matching_sign_off(commit)]


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Check DCO sign-off trailers for a Git commit range."
    )
    parser.add_argument("base", help="Base commit (excluded)")
    parser.add_argument("head", help="Head commit (included)")
    return parser.parse_args()


def main() -> int:
    args = parse_args()
    commits = commits_in_range(args.base, args.head)
    invalid = invalid_commits(commits)

    if invalid:
        print("The following commits lack a matching Signed-off-by trailer:", file=sys.stderr)
        for commit in invalid:
            print(
                f"- {commit.revision[:12]} ({commit.author_name} "
                f"<{commit.author_email}>)",
                file=sys.stderr,
            )
        print("Re-sign commits with: git commit --amend -s", file=sys.stderr)
        return 1

    print(f"DCO check passed for {len(commits)} non-merge commit(s).")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
