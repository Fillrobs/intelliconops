import json
import stat
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

from intelliconops_worker.iac.workspace_manager import WorkspaceManager


class IacWorkspaceTest(unittest.TestCase):
    def test_stable_workspace_layout_and_private_file_permissions(self) -> None:
        with TemporaryDirectory() as directory:
            manager = WorkspaceManager(Path(directory))
            workspace = manager.prepare("tenant-17", "dep-8f0f")
            manager.write_configuration(workspace, {"main.tf": "terraform {}\n"})
            variables = manager.write_variables(workspace, {"name": "web-01"})

            self.assertEqual(Path(directory).resolve() / "tenant-17" / "dep-8f0f", workspace.root)
            self.assertEqual("terraform {}\n", (workspace.config / "main.tf").read_text())
            self.assertEqual({"name": "web-01"}, json.loads(variables.read_text()))
            self.assertEqual(0o600, stat.S_IMODE(variables.stat().st_mode))
            self.assertEqual(0o700, stat.S_IMODE(workspace.root.stat().st_mode))

            manager.write_configuration(workspace, {"replacement.tf": "terraform {}\n"})
            self.assertFalse((workspace.config / "main.tf").exists())
            self.assertTrue((workspace.config / "replacement.tf").exists())

    def test_rejects_unsafe_identifiers_and_configuration_paths(self) -> None:
        with TemporaryDirectory() as directory:
            manager = WorkspaceManager(Path(directory))
            with self.assertRaisesRegex(ValueError, "Invalid tenant"):
                manager.prepare("../tenant", "deployment")

            workspace = manager.prepare("tenant", "deployment")
            with self.assertRaisesRegex(ValueError, "Invalid OpenTofu configuration path"):
                manager.write_configuration(workspace, {"../main.tf": "terraform {}"})
            with self.assertRaisesRegex(ValueError, "must end in"):
                manager.write_configuration(workspace, {"secrets.txt": "no"})

    def test_existing_run_lookup_does_not_recreate_source_directory(self) -> None:
        with TemporaryDirectory() as directory:
            manager = WorkspaceManager(Path(directory))
            workspace = manager.prepare("tenant", "deployment")
            created = manager.create_run_directory(workspace, "plan-run")

            self.assertEqual(created, manager.existing_run_directory(workspace, "plan-run"))
            with self.assertRaisesRegex(ValueError, "does not exist"):
                manager.existing_run_directory(workspace, "missing-run")


if __name__ == "__main__":
    unittest.main()
