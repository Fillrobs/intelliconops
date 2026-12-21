import os
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

from intelliconops_worker.iac.command_runner import CommandRunner
from intelliconops_worker.iac.artifact_store import ArtifactStore
from intelliconops_worker.iac.opentofu_executor import OpenTofuExecutor
from intelliconops_worker.iac.workspace_manager import WorkspaceManager


FIXTURE_CONFIGURATION = (
    Path(__file__).parent / "fixtures" / "opentofu" / "basic" / "main.tf"
).read_text()


class OpenTofuExecutorTest(unittest.TestCase):
    @unittest.skipUnless(os.getenv("RUN_REAL_OPENTOFU_TESTS") == "1", "requires the worker OpenTofu binary")
    def test_real_opentofu_validates_controlled_fixture(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            manager = WorkspaceManager(root / "iac")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner("tofu", allowed_root=manager.root),
                plugin_cache=root / "cache",
            )

            result = executor.validate_configuration(
                tenant_id="test-tenant",
                deployment_id="test-deployment",
                files={"main.tf": FIXTURE_CONFIGURATION},
            )

            self.assertTrue(result.ok, result.as_dict())

    def test_controlled_fixture_can_init_format_and_validate(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            executable = self._fake_tofu(root)
            manager = WorkspaceManager(root / "iac")
            runner = CommandRunner(str(executable), allowed_root=manager.root)
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=runner,
                plugin_cache=root / "cache",
            )

            result = executor.validate_configuration(
                tenant_id="tenant-17",
                deployment_id="deployment-8f0f",
                files={"main.tf": FIXTURE_CONFIGURATION},
            )

            self.assertTrue(result.ok)
            self.assertTrue(result.init.succeeded)
            self.assertTrue(result.fmt and result.fmt.succeeded)
            self.assertTrue(result.validate and result.validate.succeeded)
            self.assertEqual((), result.diagnostics)
            self.assertIn("-backend=false", result.init.command)
            summary = result.public_summary()
            self.assertNotIn("stdout", summary["steps"]["init"])
            self.assertNotIn("stderr", summary["steps"]["init"])

    @unittest.skipUnless(os.getenv("RUN_REAL_OPENTOFU_TESTS") == "1", "requires the worker OpenTofu binary")
    def test_real_opentofu_generates_no_change_saved_plan(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            manager = WorkspaceManager(root / "iac")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner("tofu", allowed_root=manager.root),
                plugin_cache=root / "cache",
            )

            result = executor.plan_configuration(
                tenant_id="test-tenant",
                deployment_id="test-deployment",
                run_id="test-run",
                files={"main.tf": "terraform { required_version = \">= 1.10.0, < 2.0.0\" }\n"},
                artifact_store=ArtifactStore("test-artifact-key-at-least-sixteen"),
            )

            self.assertTrue(result.ok, result.public_summary())
            self.assertEqual({"add": 0, "change": 0, "destroy": 0, "replace": 0}, result.parsed_plan["summary"])
            self.assertFalse((manager.root / "test-tenant" / "test-deployment" / "runs" / "test-run" / "tfplan").exists())

    def test_plan_artifacts_are_encrypted_and_summary_is_sanitized(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            executable = self._fake_tofu(root)
            manager = WorkspaceManager(root / "iac")
            store = ArtifactStore("test-artifact-key-at-least-sixteen")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner(str(executable), allowed_root=manager.root),
                plugin_cache=root / "cache",
            )

            result = executor.plan_configuration(
                tenant_id="tenant-17",
                deployment_id="deployment-8f0f",
                run_id="run-123",
                files={"main.tf": "terraform {}\n"},
                artifact_store=store,
            )

            self.assertTrue(result.ok, result.public_summary())
            self.assertEqual(64, len(result.plan_hash or ""))
            run = manager.root / "tenant-17" / "deployment-8f0f" / "runs" / "run-123"
            self.assertFalse((run / "tfplan").exists())
            self.assertNotIn(b"fake-sensitive-plan", (run / "tfplan.enc").read_bytes())
            self.assertEqual(b"fake-sensitive-plan", store.decrypt(run / "tfplan.enc", result.saved_plan_reference or ""))
            self.assertNotIn("stdout", result.public_summary()["steps"]["plan"])

    def test_drift_plan_does_not_create_an_actionable_saved_plan(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            executable = self._fake_tofu(root)
            manager = WorkspaceManager(root / "iac")
            store = ArtifactStore("test-artifact-key-at-least-sixteen")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner(str(executable), allowed_root=manager.root),
                plugin_cache=root / "cache",
            )

            result = executor.plan_configuration(
                tenant_id="tenant-17",
                deployment_id="deployment-8f0f",
                run_id="drift-123",
                files={"main.tf": "terraform {}\n"},
                artifact_store=store,
                save_apply_artifact=False,
            )

            self.assertTrue(result.ok, result.public_summary())
            self.assertIsNone(result.plan_hash)
            self.assertIsNone(result.saved_plan_reference)
            run = manager.root / "tenant-17" / "deployment-8f0f" / "runs" / "drift-123"
            self.assertFalse((run / "tfplan").exists())
            self.assertFalse((run / "tfplan.enc").exists())
            self.assertTrue((run / "plan.json.enc").exists())

    def test_plan_failure_returns_redacted_diagnostics(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            executable = self._fake_tofu(root)
            executable.write_text(
                executable.read_text().replace(
                    "    print('plan ok')",
                    "    print('Access denied for ssm:GetParameter; client_secret=super-secret', file=sys.stderr)\n"
                    "    raise SystemExit(1)",
                )
            )
            manager = WorkspaceManager(root / "iac")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner(str(executable), allowed_root=manager.root),
                plugin_cache=root / "cache",
            )

            result = executor.plan_configuration(
                tenant_id="tenant",
                deployment_id="deployment",
                run_id="failed-plan",
                files={"main.tf": "terraform {}\n"},
                artifact_store=ArtifactStore("test-artifact-key-at-least-sixteen"),
            )
            summary = result.public_summary()

            self.assertFalse(result.ok)
            self.assertEqual("IAC_PLAN_FAILED", result.error_code)
            self.assertIn("Access denied for ssm:GetParameter", summary["diagnostics"][0]["detail"])
            self.assertIn("client_secret=[REDACTED]", summary["diagnostics"][0]["detail"])
            self.assertNotIn("super-secret", str(summary))
            self.assertNotIn("stderr", summary["steps"]["plan"])

    def test_destroy_plan_is_saved_with_the_destroy_flag(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            executable = self._fake_tofu(root)
            manager = WorkspaceManager(root / "iac")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner(str(executable), allowed_root=manager.root),
                plugin_cache=root / "cache",
            )

            result = executor.plan_configuration(
                tenant_id="tenant-17",
                deployment_id="deployment-8f0f",
                run_id="destroy-123",
                files={"main.tf": "terraform {}\n"},
                artifact_store=ArtifactStore("test-artifact-key-at-least-sixteen"),
                destroy_plan=True,
            )

            self.assertTrue(result.ok, result.public_summary())
            self.assertIn("-destroy", result.plan.command)
            self.assertIsNotNone(result.plan_hash)
            self.assertIsNotNone(result.saved_plan_reference)

    def test_apply_uses_exact_encrypted_plan_and_encrypts_state(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            executable = self._fake_tofu(root)
            manager = WorkspaceManager(root / "iac")
            store = ArtifactStore("test-artifact-key-at-least-sixteen")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner(str(executable), allowed_root=manager.root),
                plugin_cache=root / "cache",
            )
            files = {"main.tf": "terraform {}\n"}
            plan = executor.plan_configuration(
                tenant_id="tenant-17",
                deployment_id="deployment-8f0f",
                run_id="plan-123",
                files=files,
                artifact_store=store,
            )

            applied = executor.apply_saved_plan(
                tenant_id="tenant-17",
                deployment_id="deployment-8f0f",
                plan_run_id="plan-123",
                apply_run_id="apply-456",
                files=files,
                expected_plan_hash=plan.plan_hash or "",
                saved_plan_reference=plan.saved_plan_reference or "",
                artifact_store=store,
            )

            self.assertTrue(applied.ok, applied.public_summary())
            self.assertEqual("fake-resource-id", applied.outputs["resource_id"])
            self.assertEqual("terraform_data", applied.resources[0]["resource_type"])
            workspace = manager.prepare("tenant-17", "deployment-8f0f")
            self.assertFalse((workspace.config / "terraform.tfstate").exists())
            self.assertTrue((workspace.state / "terraform.tfstate.enc").exists())
            self.assertFalse((workspace.runs / "apply-456" / "approved.tfplan").exists())

    def test_apply_rejects_tampered_plan_hash(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            executable = self._fake_tofu(root)
            manager = WorkspaceManager(root / "iac")
            store = ArtifactStore("test-artifact-key-at-least-sixteen")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner(str(executable), allowed_root=manager.root),
                plugin_cache=root / "cache",
            )
            plan = executor.plan_configuration(
                tenant_id="tenant",
                deployment_id="deployment",
                run_id="plan",
                files={"main.tf": "terraform {}\n"},
                artifact_store=store,
            )

            applied = executor.apply_saved_plan(
                tenant_id="tenant",
                deployment_id="deployment",
                plan_run_id="plan",
                apply_run_id="apply",
                files={"main.tf": "terraform {}\n"},
                expected_plan_hash="0" * 64,
                saved_plan_reference=plan.saved_plan_reference or "",
                artifact_store=store,
            )

            self.assertFalse(applied.ok)
            self.assertEqual("IAC_PLAN_HASH_MISMATCH", applied.error_code)

    def test_apply_failure_returns_limited_redacted_diagnostics(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            executable = self._fake_tofu(root)
            manager = WorkspaceManager(root / "iac")
            store = ArtifactStore("test-artifact-key-at-least-sixteen")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner(str(executable), allowed_root=manager.root),
                plugin_cache=root / "cache",
            )
            plan = executor.plan_configuration(
                tenant_id="tenant",
                deployment_id="deployment",
                run_id="plan",
                files={"main.tf": "terraform {}\n"},
                artifact_store=store,
            )
            executable.write_text(
                executable.read_text().replace(
                    "    print('apply ok')",
                    "    print('Error: requested VM size is unavailable; client_secret=super-secret', file=sys.stderr)\n"
                    "    raise SystemExit(1)",
                )
            )

            applied = executor.apply_saved_plan(
                tenant_id="tenant",
                deployment_id="deployment",
                plan_run_id="plan",
                apply_run_id="apply",
                files={"main.tf": "terraform {}\n"},
                expected_plan_hash=plan.plan_hash or "",
                saved_plan_reference=plan.saved_plan_reference or "",
                artifact_store=store,
            )
            summary = applied.public_summary()

            self.assertFalse(applied.ok)
            self.assertEqual("IAC_APPLY_FAILED", applied.error_code)
            self.assertIn("requested VM size is unavailable", summary["diagnostics"][0]["detail"])
            self.assertIn("client_secret=[REDACTED]", summary["diagnostics"][0]["detail"])
            self.assertNotIn("super-secret", str(summary))
            self.assertNotIn("stderr", summary["steps"]["apply"])

    def test_diagnostics_report_pinned_worker_version(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            executable = self._fake_tofu(root)
            manager = WorkspaceManager(root / "iac")
            executor = OpenTofuExecutor(
                workspace_manager=manager,
                command_runner=CommandRunner(str(executable), allowed_root=manager.root),
                plugin_cache=root / "cache",
            )

            diagnostics = executor.diagnostics()

            self.assertTrue(diagnostics["available"])
            self.assertEqual("1.12.5", diagnostics["version"])

    @staticmethod
    def _fake_tofu(root: Path) -> Path:
        executable = root / "tofu"
        executable.write_text(
            "#!/usr/bin/env python3\n"
            "import json, sys\n"
            "from pathlib import Path\n"
            "args = sys.argv[1:]\n"
            "if args[:2] == ['version', '-json']:\n"
            "    print(json.dumps({'terraform_version': '1.12.5'}))\n"
            "elif args and args[0] == 'validate':\n"
            "    print(json.dumps({'valid': True, 'diagnostics': []}))\n"
            "elif args and args[0] == 'plan':\n"
            "    out = next(arg.split('=', 1)[1] for arg in args if arg.startswith('-out='))\n"
            "    Path(out).write_bytes(b'fake-sensitive-plan')\n"
            "    print('plan ok')\n"
            "elif args and args[0] == 'apply':\n"
            "    if Path(args[-1]).read_bytes() != b'fake-sensitive-plan': raise SystemExit(3)\n"
            "    Path('terraform.tfstate').write_text(json.dumps({'fake': 'state'}))\n"
            "    print('apply ok')\n"
            "elif args and args[0] == 'output':\n"
            "    print(json.dumps({'resource_id': {'sensitive': False, 'value': 'fake-resource-id'}, 'secret': {'sensitive': False, 'value': 'hidden'}}))\n"
            "elif args[:2] == ['show', '-json'] and len(args) == 2:\n"
            "    print(json.dumps({'values': {'root_module': {'resources': [{'address': 'terraform_data.phase5', 'type': 'terraform_data', 'provider_name': 'terraform.io/builtin/terraform', 'values': {'id': 'fake-resource-id', 'input': 'secret'}, 'sensitive_values': {}}]}}}))\n"
            "elif args[:2] == ['show', '-json']:\n"
            "    print(json.dumps({'format_version': '1.2', 'resource_changes': []}))\n"
            "elif args and args[0] in {'init', 'fmt'}:\n"
            "    print(args[0] + ' ok')\n"
            "else:\n"
            "    print('unsupported', file=sys.stderr)\n"
            "    raise SystemExit(2)\n"
        )
        executable.chmod(0o755)
        return executable


if __name__ == "__main__":
    unittest.main()
