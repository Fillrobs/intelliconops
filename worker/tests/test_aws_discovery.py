import json
import subprocess
import unittest
from unittest.mock import patch

from intelliconops_worker.models import Credentials
from intelliconops_worker.providers.aws import _discover_aws


class AwsDiscoveryTests(unittest.TestCase):
    def setUp(self) -> None:
        self.credentials = Credentials(
            aws_role_arn="arn:aws:iam::123456789012:role/discovery",
            aws_trust_anchor_arn="arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/test",
            aws_profile_arn="arn:aws:rolesanywhere:eu-west-2:123456789012:profile/test",
        )
        material = patch("pathlib.Path.is_file", return_value=True)
        material.start()
        self.addCleanup(material.stop)

    @patch("subprocess.run")
    def test_normalizes_optional_ec2_fields_to_response_strings(self, run) -> None:
        run.side_effect = [
            subprocess.CompletedProcess([], 0, json.dumps({
                "Account": "123456789012",
                "Arn": "arn:aws:sts::123456789012:assumed-role/demo/session",
            }), ""),
            subprocess.CompletedProcess([], 0, json.dumps([[
                {
                    "InstanceId": "i-test",
                    "Tags": [{"Key": "Name", "Value": "demo-router"}],
                    "State": "running",
                    "InstanceType": "t4g.nano",
                    "VpcId": None,
                }
            ]]), ""),
        ]

        result = _discover_aws("eu-west-2", self.credentials)

        self.assertTrue(result["ok"])
        self.assertEqual("", result["resources"][0]["resource_group"])
        self.assertEqual("i-test", result["resources"][0]["external_id"])

    @patch("subprocess.run")
    def test_ec2_api_failure_is_not_reported_as_an_empty_success(self, run) -> None:
        run.side_effect = [
            subprocess.CompletedProcess([], 0, json.dumps({
                "Account": "123456789012",
                "Arn": "arn:aws:sts::123456789012:assumed-role/demo/session",
            }), ""),
            subprocess.CompletedProcess([], 254, "", "AccessDenied"),
        ]

        result = _discover_aws("eu-west-2", self.credentials)

        self.assertFalse(result["ok"])
        self.assertEqual([], result["resources"])
        self.assertIn("AccessDenied", result["error"])


if __name__ == "__main__":
    unittest.main()
