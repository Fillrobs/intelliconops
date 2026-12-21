import subprocess
from pathlib import Path
import unittest
from unittest.mock import patch

from intelliconops_worker.main import preflight
from intelliconops_worker.models import Credentials, PreflightRequest


class AwsPreflightTest(unittest.TestCase):
    def setUp(self) -> None:
        material = patch("pathlib.Path.is_file", return_value=True)
        material.start()
        self.addCleanup(material.stop)

    def request(self) -> PreflightRequest:
        return PreflightRequest(
            provider="aws",
            credentials=Credentials(
                aws_role_arn="arn:aws:iam::123456789012:role/build",
                aws_trust_anchor_arn="arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/test",
                aws_profile_arn="arn:aws:rolesanywhere:eu-west-2:123456789012:profile/test",
            ),
            location="eu-west-2",
            size="t4g.micro",
            image="ami-0123456789abcdef0",
            subnet_id="subnet-0123456789abcdef0",
        )

    @patch("intelliconops_worker.providers.aws.subprocess.run")
    def test_aws_request_runs_preflight_without_requiring_a_job_vm(self, run) -> None:
        responses = [
            subprocess.CompletedProcess([], 0, '{"Account":"123456789012","Arn":"arn:aws:sts::123456789012:assumed-role/build/session"}', ''),
            subprocess.CompletedProcess([], 0, 'subnet-0123456789abcdef0\n', ''),
            subprocess.CompletedProcess([], 0, 'sg-0123456789abcdef0\n', ''),
            subprocess.CompletedProcess([], 0, 'intelliconops-key\n', ''),
            subprocess.CompletedProcess([], 0, 't4g.micro\n', ''),
            subprocess.CompletedProcess([], 0, 'ami-0123456789abcdef0\n', ''),
        ]
        def execute(command, **kwargs):
            env = kwargs["env"]
            self.assertIn(self.request().credentials.aws_role_arn, Path(env["AWS_CONFIG_FILE"]).read_text())
            self.assertEqual("/dev/null", env["AWS_SHARED_CREDENTIALS_FILE"])
            return responses.pop(0)

        run.side_effect = execute

        result = preflight(self.request())

        self.assertTrue(result.ok)
        self.assertEqual(6, len(result.checks))
        self.assertEqual("aws_identity", result.checks[0].key)
        self.assertIn("assumed-role/build/session", result.checks[0].message)
        self.assertTrue(all(check.status == "pass" for check in result.checks))

    @patch("intelliconops_worker.providers.aws.subprocess.run")
    def test_permission_failures_are_not_reported_as_missing_resources(self, run) -> None:
        run.side_effect = [
            subprocess.CompletedProcess([], 0, '{"Account":"123456789012"}', ""),
            *[subprocess.CompletedProcess([], 254, "", "AccessDenied") for _ in range(5)],
        ]
        result = preflight(self.request())
        self.assertFalse(result.ok)
        for check in result.checks[1:]:
            self.assertIn("AccessDenied", check.message)

    @patch("intelliconops_worker.providers.aws.subprocess.run")
    def test_failed_aws_identity_returns_a_structured_failed_check(self, run) -> None:
        run.return_value = subprocess.CompletedProcess([], 255, '', 'profile credentials expired')

        result = preflight(self.request())

        self.assertFalse(result.ok)
        self.assertEqual("aws_identity", result.checks[0].key)
        self.assertEqual("fail", result.checks[0].status)

    @patch("intelliconops_worker.providers.aws.subprocess.run")
    def test_preflight_checks_the_blueprints_configured_group_and_key(self, run) -> None:
        run.side_effect = [
            subprocess.CompletedProcess([], 0, '{"Account":"123456789012"}', ""),
            subprocess.CompletedProcess([], 0, 'subnet-0123456789abcdef0\n', ''),
            subprocess.CompletedProcess([], 254, '', 'configured security group not found'),
            subprocess.CompletedProcess([], 0, 'blueprint-key\n', ''),
            subprocess.CompletedProcess([], 0, 't4g.micro\n', ''),
            subprocess.CompletedProcess([], 0, 'ami-0123456789abcdef0\n', ''),
        ]
        request = self.request().model_copy(update={
            "security_group_id": "sg-0123456789abcdef0",
            "key_name": "blueprint-key",
        })

        result = preflight(request)

        self.assertFalse(result.ok)
        group = next(check for check in result.checks if check.key == "aws_security_group")
        self.assertEqual("fail", group.status)
        self.assertIn("configured security group not found", group.message)
        group_command = run.call_args_list[2].args[0]
        key_command = run.call_args_list[3].args[0]
        self.assertIn("--group-ids", group_command)
        self.assertIn(request.security_group_id, group_command)
        self.assertIn(request.key_name, key_command)


if __name__ == "__main__":
    unittest.main()
