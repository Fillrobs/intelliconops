import subprocess
import unittest
from pathlib import Path
from unittest.mock import patch

from intelliconops_worker.main import execute_cli
from intelliconops_worker.models import CliExecuteRequest, JobRequest
from intelliconops_worker.providers.aws import AwsProvider


class AwsCliAuthenticationTests(unittest.TestCase):
    def request(self, **overrides) -> CliExecuteRequest:
        values = {
            "command": "aws sts get-caller-identity --profile intelliconops",
            "provider": "aws",
            "timeout_seconds": 30,
            "aws_role_arn": "arn:aws:iam::123456789012:role/intelliconops-worker",
            "aws_trust_anchor_arn": "arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/anchor-id",
            "aws_profile_arn": "arn:aws:rolesanywhere:eu-west-2:123456789012:profile/profile-id",
        }
        values.update(overrides)
        return CliExecuteRequest(**values)

    @patch.object(Path, "is_file", return_value=True)
    def test_builds_an_isolated_roles_anywhere_profile(self, _is_file) -> None:
        captured = {}

        def run(command, **kwargs):
            captured["command"] = command
            captured["env"] = kwargs["env"]
            captured["config"] = Path(kwargs["env"]["AWS_CONFIG_FILE"]).read_text()
            return subprocess.CompletedProcess(command, 0, stdout="identity ok\n", stderr="")

        with patch("intelliconops_worker.main.subprocess.run", side_effect=run):
            response = execute_cli(self.request())

        self.assertTrue(response.success)
        self.assertEqual("/dev/null", captured["env"]["AWS_SHARED_CREDENTIALS_FILE"])
        self.assertIn("credential_process = /usr/local/bin/aws_signing_helper", captured["config"])
        self.assertIn("--trust-anchor-arn arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/anchor-id", captured["config"])
        self.assertFalse(Path(captured["env"]["AWS_CONFIG_FILE"]).exists())

    def test_rejects_aws_execution_without_roles_anywhere_arns(self) -> None:
        response = execute_cli(CliExecuteRequest(
            command="aws sts get-caller-identity --profile intelliconops",
            provider="aws",
            timeout_seconds=30,
        ))

        self.assertFalse(response.success)
        self.assertIn("Roles Anywhere", response.error or "")


class AwsLifecycleAuthenticationTests(unittest.TestCase):
    def job(self, action: str) -> JobRequest:
        return JobRequest(
            job_id=1,
            action=action,
            provider="aws",
            credentials=AwsCliAuthenticationTests().request().model_dump(include={
                "aws_role_arn", "aws_trust_anchor_arn", "aws_profile_arn",
            }),
            vm={
                "name": "example", "external_id": "i-12345678", "region": "eu-west-2",
                "resource_group": "test", "size": "t3.micro", "image": "ubuntu-24.04",
                "os_disk_gb": 16, "network": {"subnet_id": "subnet-12345678"},
            },
            compensate_resources=[{
                "resource_type": "virtual_machine", "resource_id": "i-12345678", "name": "example",
            }],
        )

    @patch.object(Path, "is_file", return_value=True)
    def test_stop_uses_isolated_account_credentials_for_every_command(self, _is_file) -> None:
        configs = []

        def run(command, **kwargs):
            env = kwargs["env"]
            config = Path(env["AWS_CONFIG_FILE"])
            configs.append(config)
            self.assertIn("role/intelliconops-worker", config.read_text())
            self.assertEqual("/dev/null", env["AWS_SHARED_CREDENTIALS_FILE"])
            self.assertNotIn("AWS_ACCESS_KEY_ID", env)
            if "stop-instances" in command:
                output = "{}"
            elif "Reservations[0].Instances[0].State.Name" in command:
                output = '"stopped"'
            else:
                output = '{"State":{"Name":"stopped"}}'
            return subprocess.CompletedProcess(command, 0, stdout=output, stderr="")

        job = self.job("stop")
        with patch("intelliconops_worker.providers.aws.subprocess.run", side_effect=run):
            result = AwsProvider(job).execute(job)
        self.assertEqual("stopped", result["status"])
        self.assertEqual(3, len(configs))
        self.assertTrue(all(not config.exists() for config in configs))

    @patch.object(Path, "is_file", return_value=True)
    def test_denied_lifecycle_commands_are_reported_without_waiting_or_success(self, _is_file) -> None:
        for action in ("start", "stop", "restart", "delete", "compensate"):
            with self.subTest(action=action):
                job = self.job(action)
                provider = AwsProvider(job)
                with patch("intelliconops_worker.providers.aws.subprocess.run", return_value=subprocess.CompletedProcess(
                    [], 254, stdout="", stderr="UnauthorizedOperation"
                )) as run:
                    with self.assertRaisesRegex(RuntimeError, "UnauthorizedOperation"):
                        provider.execute(job)
                self.assertEqual(1, run.call_count)
                if action == "compensate":
                    self.assertEqual("failed", provider.resource_ledger.snapshot()[0]["status"])

    def test_missing_account_identity_never_falls_back_to_host_profile(self) -> None:
        job = self.job("stop").model_copy(update={"credentials": self.job("stop").credentials.model_copy(update={
            "aws_profile_arn": None,
        })})
        with patch("intelliconops_worker.providers.aws.subprocess.run") as run:
            with self.assertRaisesRegex(ValueError, "Roles Anywhere"):
                AwsProvider(job).execute(job)
        run.assert_not_called()

    @patch.object(Path, "is_file", return_value=True)
    def test_create_uses_account_identity_for_run_instances_too(self, _is_file) -> None:
        commands = []

        def run(command, **kwargs):
            commands.append(command)
            self.assertIn("role/intelliconops-worker", Path(kwargs["env"]["AWS_CONFIG_FILE"]).read_text())
            if "get-parameter" in command:
                output = "ami-12345678"
            elif "describe-security-groups" in command:
                output = "sg-12345678"
            elif "run-instances" in command:
                output = "i-12345678"
            elif "Reservations[0].Instances[0].State.Name" in command:
                output = '"running"'
            else:
                output = '{"State":{"Name":"running"}}'
            return subprocess.CompletedProcess(command, 0, stdout=output, stderr="")

        job = self.job("create")
        with patch("intelliconops_worker.providers.aws.subprocess.run", side_effect=run):
            result = AwsProvider(job).execute(job)
        self.assertEqual("running", result["status"])
        self.assertTrue(any("run-instances" in command for command in commands))


if __name__ == "__main__":
    unittest.main()
