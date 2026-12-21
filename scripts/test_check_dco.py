from __future__ import annotations

import unittest

from check_dco import Commit, has_matching_sign_off, invalid_commits


class CheckDcoTest(unittest.TestCase):
    def test_accepts_exact_author_sign_off(self) -> None:
        commit = Commit(
            revision="abc123",
            author_name="Example Maintainer",
            author_email="maintainer@example.test",
            message="fix: safe change\n\nSigned-off-by: Example Maintainer <maintainer@example.test>\n",
        )

        self.assertTrue(has_matching_sign_off(commit))

    def test_accepts_case_insensitive_author_sign_off(self) -> None:
        commit = Commit(
            revision="abc123",
            author_name="Example Maintainer",
            author_email="Maintainer@Example.Test",
            message="fix: safe change\n\nsigned-off-by: EXAMPLE MAINTAINER <MAINTAINER@EXAMPLE.TEST>",
        )

        self.assertTrue(has_matching_sign_off(commit))

    def test_rejects_another_contributors_sign_off(self) -> None:
        commit = Commit(
            revision="abc123",
            author_name="Example Maintainer",
            author_email="maintainer@example.test",
            message="fix: safe change\n\nSigned-off-by: Another Person <another@example.test>\n",
        )

        self.assertFalse(has_matching_sign_off(commit))

    def test_rejects_co_authored_by_as_dco_substitute(self) -> None:
        commit = Commit(
            revision="abc123",
            author_name="Example Maintainer",
            author_email="maintainer@example.test",
            message="fix: safe change\n\nCo-authored-by: Example Maintainer <maintainer@example.test>\n",
        )

        self.assertFalse(has_matching_sign_off(commit))

    def test_reports_all_invalid_commits(self) -> None:
        valid = Commit(
            revision="valid",
            author_name="Example",
            author_email="example@example.test",
            message="Signed-off-by: Example <example@example.test>",
        )
        invalid = Commit(
            revision="invalid",
            author_name="Other",
            author_email="other@example.test",
            message="No sign-off",
        )

        self.assertEqual([invalid], invalid_commits([valid, invalid]))


if __name__ == "__main__":
    unittest.main()
