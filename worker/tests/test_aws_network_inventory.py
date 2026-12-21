import json
from pathlib import Path
import subprocess
import unittest
from unittest.mock import patch

from intelliconops_worker.main import list_subnets, list_security_groups, vm_sizes
from intelliconops_worker.models import Credentials, SubnetListRequest, SecurityGroupListRequest, VmSizeCatalogRequest
from fastapi import HTTPException


class AwsNetworkInventoryTests(unittest.TestCase):
    def setUp(self) -> None:
        self.credentials = Credentials(
            aws_role_arn="arn:aws:iam::123456789012:role/network",
            aws_trust_anchor_arn="arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/test",
            aws_profile_arn="arn:aws:rolesanywhere:eu-west-2:123456789012:profile/test",
        )
        material = patch("pathlib.Path.is_file", return_value=True)
        material.start()
        self.addCleanup(material.stop)

    @patch("subprocess.run")
    def test_subnets_and_vpcs_use_the_selected_account_and_preserve_scope(self, run) -> None:
        configs = []

        def execute(command, **kwargs):
            env = kwargs["env"]
            config = Path(env["AWS_CONFIG_FILE"])
            configs.append(config)
            self.assertIn(self.credentials.aws_role_arn, config.read_text())
            self.assertEqual("/dev/null", env["AWS_SHARED_CREDENTIALS_FILE"])
            self.assertIn("Name=tag:ManagedBy,Values=IntelliconOps", command)
            self.assertEqual("eu-west-2", command[command.index("--region") + 1])
            output = (
                [{"id": "subnet-test", "name": "workload", "cidr": "10.20.1.0/24", "az": "eu-west-2a", "vpc": "vpc-test"}]
                if "describe-subnets" in command else [{"id": "vpc-test", "name": "demo"}]
            )
            return subprocess.CompletedProcess(command, 0, json.dumps(output), "")

        run.side_effect = execute
        result = list_subnets(SubnetListRequest(provider="aws", credentials=self.credentials, region="eu-west-2"))
        self.assertTrue(result.ok)
        self.assertEqual("subnet-test", result.subnets[0].id)
        self.assertEqual("demo", result.subnets[0].vnet_name)
        self.assertEqual(configs[0], configs[1])
        self.assertFalse(configs[0].exists())

    @patch("subprocess.run")
    def test_denied_subnet_lookup_is_an_explicit_failure(self, run) -> None:
        run.return_value = subprocess.CompletedProcess([], 254, "", "AccessDenied")
        result = list_subnets(SubnetListRequest(provider="aws", credentials=self.credentials, region="eu-west-2"))
        self.assertFalse(result.ok)
        self.assertEqual("AccessDenied", result.error)
        self.assertEqual([], result.subnets)
        self.assertEqual(1, run.call_count)

    @patch("subprocess.run")
    def test_denied_vpc_lookup_is_an_explicit_failure(self, run) -> None:
        run.side_effect = [
            subprocess.CompletedProcess([], 0, "[]", ""),
            subprocess.CompletedProcess([], 254, "", "AccessDenied"),
        ]
        result = list_subnets(SubnetListRequest(provider="aws", credentials=self.credentials, region="eu-west-2"))
        self.assertFalse(result.ok)
        self.assertEqual("AccessDenied", result.error)

    @patch("subprocess.run")
    def test_security_groups_use_the_same_account_environment(self, run) -> None:
        run.side_effect = [
            subprocess.CompletedProcess([], 0, '["vpc-test"]', ""),
            subprocess.CompletedProcess([], 0, '[{"id":"sg-test","name":"workload","description":"","vpc_id":"vpc-test"}]', ""),
        ]
        result = list_security_groups(SecurityGroupListRequest(provider="aws", credentials=self.credentials, region="eu-west-2"))
        self.assertTrue(result.ok)
        self.assertEqual("sg-test", result.security_groups[0].id)
        first, second = run.call_args_list
        self.assertEqual(first.kwargs["env"], second.kwargs["env"])
        self.assertIn("Name=vpc-id,Values=vpc-test", second.args[0])
        self.assertFalse(Path(first.kwargs["env"]["AWS_CONFIG_FILE"]).exists())

    @patch("subprocess.run")
    def test_instance_types_use_the_account_profile(self, run) -> None:
        def execute(command, **kwargs):
            config = Path(kwargs["env"]["AWS_CONFIG_FILE"])
            self.assertIn(self.credentials.aws_role_arn, config.read_text())
            return subprocess.CompletedProcess(command, 0, '[{"name":"t4g.nano","vcpus":2,"memory_gb":512}]', "")

        run.side_effect = execute
        result = vm_sizes(VmSizeCatalogRequest(provider="aws", credentials=self.credentials, location="eu-west-2"))
        self.assertEqual("t4g.nano", result.sizes[0].name)
        self.assertEqual(0.5, result.sizes[0].memory_gb)

    @patch("subprocess.run")
    def test_instance_type_permission_failure_is_not_an_empty_catalog(self, run) -> None:
        run.return_value = subprocess.CompletedProcess([], 254, "", "AccessDenied")
        with self.assertRaises(HTTPException) as error:
            vm_sizes(VmSizeCatalogRequest(provider="aws", credentials=self.credentials, location="eu-west-2"))
        self.assertIn("AccessDenied", str(error.exception.detail))


if __name__ == "__main__":
    unittest.main()
