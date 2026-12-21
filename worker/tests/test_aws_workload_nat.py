import subprocess
import unittest
from contextlib import contextmanager
from unittest.mock import patch

from intelliconops_worker.main import _apply_aws_nat_route, _check_nat_iptables, _ssh_router
from intelliconops_worker.models import Credentials


class AwsWorkloadNatRouteTest(unittest.TestCase):
    def credentials(self) -> Credentials:
        return Credentials(
            aws_role_arn="arn:aws:iam::123456789012:role/intelliconops-worker",
            aws_trust_anchor_arn="arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/test",
            aws_profile_arn="arn:aws:rolesanywhere:eu-west-2:123456789012:profile/test",
        )

    @contextmanager
    def account_environment(self, credentials):
        self.assertEqual(self.credentials(), credentials)
        yield {"AWS_CONFIG_FILE": "/tmp/isolated-roles-anywhere-config"}

    @patch("intelliconops_worker.main.subprocess.run")
    @patch("intelliconops_worker.providers.aws.aws_account_environment")
    def test_enable_uses_isolated_credentials_and_replaces_an_existing_route(self, environment, run) -> None:
        environment.side_effect = self.account_environment
        run.side_effect = [
            subprocess.CompletedProcess([], 0, "rtb-0123456789abcdef0\n", ""),
            subprocess.CompletedProcess([], 0, "sg-0123456789abcdef0\n", ""),
            subprocess.CompletedProcess([], 0, "eni-0123456789abcdef0\n", ""),
            subprocess.CompletedProcess([], 0, "", ""),
            subprocess.CompletedProcess([], 254, "", "RouteAlreadyExists"),
            subprocess.CompletedProcess([], 0, "", ""),
        ]

        ok, message = _apply_aws_nat_route(True, {
            "aws_region": "eu-west-2",
            "aws_vpc_id": "vpc-0123456789abcdef0",
            "router_instance_name": "intelliconops-wg-router",
        }, self.credentials(), "10.1.1.0/24")

        self.assertTrue(ok)
        self.assertIn("eni-0123456789abcdef0", message)
        commands = [call.args[0] for call in run.call_args_list]
        self.assertTrue(all(call.kwargs["env"]["AWS_CONFIG_FILE"] == "/tmp/isolated-roles-anywhere-config" for call in run.call_args_list))
        self.assertIn("Name=vpc-id,Values=vpc-0123456789abcdef0", commands[0])
        self.assertIn("Name=tag:ManagedBy,Values=IntelliconOps", commands[2])
        self.assertIn("authorize-security-group-ingress", commands[3])
        self.assertIn("10.1.1.0/24", commands[3][-1])
        self.assertIn("replace-route", commands[5])

    @patch("intelliconops_worker.main.subprocess.run")
    @patch("intelliconops_worker.providers.aws.aws_account_environment")
    def test_permission_failure_is_reported_instead_of_claiming_the_router_is_missing(self, environment, run) -> None:
        environment.side_effect = self.account_environment
        run.return_value = subprocess.CompletedProcess([], 254, "", "AccessDenied: ec2:DescribeRouteTables")

        ok, message = _apply_aws_nat_route(True, {
            "aws_region": "eu-west-2",
            "aws_vpc_id": "vpc-0123456789abcdef0",
        }, self.credentials(), "10.1.1.0/24")

        self.assertFalse(ok)
        self.assertIn("AccessDenied", message)
        self.assertIn("private route-table lookup", message)
        self.assertNotIn("router instance ENI", message)


class RouterNatIptablesTest(unittest.TestCase):
    @patch("intelliconops_worker.main._ssh_router")
    def test_status_uses_the_router_default_uplink_instead_of_eth0(self, ssh_router) -> None:
        ssh_router.return_value = subprocess.CompletedProcess([], 0, "NAT_ACTIVE\n", "")

        active = _check_nat_iptables("10.99.0.1", "ubuntu", "10.1.1.0/24")

        self.assertTrue(active)
        script = ssh_router.call_args.args[2]
        self.assertIn("route show default", script)
        self.assertIn('-o "$UPLINK"', script)
        self.assertNotIn("-o eth0", script)

    @patch("intelliconops_worker.main.subprocess.run")
    def test_router_script_is_passed_as_one_quoted_remote_shell_argument(self, run) -> None:
        run.return_value = subprocess.CompletedProcess([], 0, "", "")
        script = "UPLINK=$(ip route); echo '$UPLINK'"

        _ssh_router("10.99.0.1", "ubuntu", script)

        command = run.call_args.args[0]
        self.assertEqual(["sudo", "bash", "-c"], command[-4:-1])
        self.assertNotEqual(script, command[-1])
        self.assertIn("UPLINK=", command[-1])


if __name__ == "__main__":
    unittest.main()
