from __future__ import annotations

import tempfile
import unittest
from pathlib import Path

from dev_up import (
    DEFAULT_DATABASE_VOLUME,
    DatabaseSelectionError,
    read_env_value,
    select_database_volume,
    validate_volume_name,
)


class DevelopmentDatabaseSelectionTest(unittest.TestCase):
    def test_creates_stable_default_when_no_database_exists(self) -> None:
        selection = select_database_volume(
            explicit=None, configured=None, available=set()
        )

        self.assertEqual(selection.name, DEFAULT_DATABASE_VOLUME)
        self.assertFalse(selection.exists)
        self.assertEqual(selection.source, "new database")

    def test_reuses_stable_default(self) -> None:
        selection = select_database_volume(
            explicit=None,
            configured=None,
            available={DEFAULT_DATABASE_VOLUME, "intelliconops-v1_postgres_data"},
        )

        self.assertEqual(selection.name, DEFAULT_DATABASE_VOLUME)
        self.assertTrue(selection.exists)

    def test_discovers_one_legacy_database(self) -> None:
        selection = select_database_volume(
            explicit=None,
            configured=None,
            available={"intelliconops-v1_postgres_data", "unrelated_cache"},
        )

        self.assertEqual(selection.name, "intelliconops-v1_postgres_data")
        self.assertEqual(selection.source, "automatic discovery")

    def test_default_env_value_still_allows_legacy_discovery(self) -> None:
        selection = select_database_volume(
            explicit=None,
            configured=DEFAULT_DATABASE_VOLUME,
            available={"intelliconops-v1_postgres_data"},
        )

        self.assertEqual(selection.name, "intelliconops-v1_postgres_data")
        self.assertEqual(selection.source, "automatic discovery")

    def test_does_not_automatically_adopt_staging_database(self) -> None:
        selection = select_database_volume(
            explicit=None,
            configured=None,
            available={"intelliconops-staging_postgres_data"},
        )

        self.assertEqual(selection.name, DEFAULT_DATABASE_VOLUME)
        self.assertFalse(selection.exists)

    def test_requires_explicit_choice_for_multiple_legacy_databases(self) -> None:
        with self.assertRaisesRegex(DatabaseSelectionError, "refusing to guess"):
            select_database_volume(
                explicit=None,
                configured=None,
                available={
                    "intelliconops-v1_postgres_data",
                    "intelliconops-archive_postgres_data",
                },
            )

    def test_command_line_choice_wins(self) -> None:
        selection = select_database_volume(
            explicit="intelliconops-archive_postgres_data",
            configured="intelliconops-configured_postgres_data",
            available={"intelliconops-archive_postgres_data"},
        )

        self.assertEqual(selection.name, "intelliconops-archive_postgres_data")
        self.assertTrue(selection.exists)
        self.assertEqual(selection.source, "command line")

    def test_configured_nonexistent_volume_is_a_new_database(self) -> None:
        selection = select_database_volume(
            explicit=None,
            configured="intelliconops-review_postgres_data",
            available=set(),
        )

        self.assertEqual(selection.name, "intelliconops-review_postgres_data")
        self.assertFalse(selection.exists)

    def test_rejects_unsafe_volume_name(self) -> None:
        with self.assertRaises(DatabaseSelectionError):
            validate_volume_name("../../database")

    def test_reads_only_the_requested_dotenv_value(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            dotenv = Path(temporary) / ".env"
            dotenv.write_text(
                "DB_PASSWORD=do-not-return\n"
                "export POSTGRES_VOLUME_NAME='intelliconops-review_postgres_data'\n",
                encoding="utf-8",
            )

            self.assertEqual(
                read_env_value(dotenv, "POSTGRES_VOLUME_NAME"),
                "intelliconops-review_postgres_data",
            )


if __name__ == "__main__":
    unittest.main()
