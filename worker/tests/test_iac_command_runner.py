import sys
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

from intelliconops_worker.iac.command_runner import CommandRunner, CommandRunnerError


class IacCommandRunnerTest(unittest.TestCase):
    def test_arguments_are_passed_without_a_shell_and_secrets_are_redacted(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            script = root / "arguments.py"
            script.write_text(
                "import json, os, sys\n"
                "print(json.dumps({'args': sys.argv[1:], 'secret': os.environ.get('TEST_SECRET')}))\n"
            )
            runner = CommandRunner(sys.executable, allowed_root=root)

            result = runner.run(
                (str(script), "value; touch should-not-exist", "secret-value"),
                cwd=root,
                environment={"TEST_SECRET": "secret-value"},
                sensitive_values=("secret-value",),
            )

            self.assertTrue(result.succeeded)
            self.assertFalse((root / "should-not-exist").exists())
            self.assertNotIn("secret-value", result.stdout)
            self.assertNotIn("secret-value", " ".join(result.command))
            self.assertIn("[REDACTED]", result.stdout)

    def test_timeout_terminates_the_process(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            script = root / "wait.py"
            script.write_text("import time\ntime.sleep(10)\n")
            runner = CommandRunner(sys.executable, allowed_root=root)

            result = runner.run((str(script),), cwd=root, timeout_seconds=1)

            self.assertTrue(result.timed_out)
            self.assertFalse(result.succeeded)

    def test_working_directory_must_stay_under_the_approved_root(self) -> None:
        with TemporaryDirectory() as allowed, TemporaryDirectory() as outside:
            runner = CommandRunner(sys.executable, allowed_root=Path(allowed))

            with self.assertRaisesRegex(CommandRunnerError, "outside the approved IaC root"):
                runner.run(("--version",), cwd=Path(outside))

    def test_output_is_bounded(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            script = root / "output.py"
            script.write_text("print('x' * 1000)\n")
            runner = CommandRunner(sys.executable, allowed_root=root, max_output_chars=100)

            result = runner.run((str(script),), cwd=root)

            self.assertTrue(result.output_truncated)
            self.assertLessEqual(len(result.stdout), 100)


if __name__ == "__main__":
    unittest.main()
