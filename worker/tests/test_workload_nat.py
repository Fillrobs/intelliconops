import json
import subprocess
import unittest
from contextlib import contextmanager
from unittest.mock import patch

from pydantic import ValidationError

from intelliconops_worker.main import _apply_aws_nat_route, _check_nat_iptables, _ssh_router
from intelliconops_worker.models import Credentials, WorkloadNatRequest

SUBNET = "10.1.1.0/24"
CONFIG = {
    "aws_region": "eu-west-2",
    "aws_vpc_id": "vpc-0123456789abcdef0",
    "router_instance_name": "intelliconops-wg-router",
}
ROLE = {
    "aws_role_arn": "arn:aws:iam::123456789012:role/build",
    "aws_trust_anchor_arn": "arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/test",
    "aws_profile_arn": "arn:aws:rolesanywhere:eu-west-2:123456789012:profile/test",
}


def done(returncode: int = 0, stdout: str = "", stderr: str = "") -> subprocess.CompletedProcess:
    return subprocess.CompletedProcess([], returncode, stdout, stderr)


class WorkloadNatRequestTests(unittest.TestCase):
    def request(self, **overrides) -> WorkloadNatRequest:
        return WorkloadNatRequest(**{
            "enabled": True,
            "provider": "aws",
            "credentials": ROLE,
            "router_tunnel_ip": "10.99.1.2",
            "router_ssh_user": "ubuntu",
            "workload_subnet": SUBNET,
            **overrides,
        })

    def test_request_keeps_account_roles_anywhere_credentials(self):
        self.assertEqual(ROLE["aws_role_arn"], self.request().credentials.aws_role_arn)

    def test_request_rejects_a_workload_subnet_that_is_not_a_cidr(self):
        with self.assertRaises(ValidationError):
            self.request(workload_subnet="10.1.1.0/24; reboot")


class AwsWorkloadNatRouteTests(unittest.TestCase):
    def setUp(self):
        self.credentials = Credentials(**ROLE)

        @contextmanager
        def account_environment(credentials):
            self.assertEqual(self.credentials, credentials)
            yield {"AWS_CONFIG_FILE": "/tmp/account-config"}

        environment = patch(
            "intelliconops_worker.providers.aws.aws_account_environment", side_effect=account_environment,
        )
        environment.start()
        self.addCleanup(environment.stop)
        run = patch("intelliconops_worker.main.subprocess.run")
        self.run = run.start()
        self.addCleanup(run.stop)

    def commands(self) -> list[list[str]]:
        return [call.args[0] for call in self.run.call_args_list]

    def operations(self) -> list[str]:
        return [command[7] for command in self.commands()]

    def test_enable_admits_the_workload_subnet_on_the_router_group_and_routes_through_its_eni(self):
        self.run.side_effect = [
            done(stdout="rtb-0123456789abcdef0\n"),
            done(stdout="sg-0123456789abcdef0\n"),
            done(stdout="eni-0123456789abcdef0\n"),
            done(),
            done(254, stderr="RouteAlreadyExists"),
            done(),
        ]

        ok, message = _apply_aws_nat_route(True, CONFIG, self.credentials, SUBNET)

        self.assertTrue(ok, message)
        self.assertEqual([
            "describe-route-tables", "describe-security-groups", "describe-instances",
            "authorize-security-group-ingress", "create-route", "replace-route",
        ], self.operations())
        self.assertTrue(all(
            call.kwargs["env"] == {"AWS_CONFIG_FILE": "/tmp/account-config"} for call in self.run.call_args_list
        ))
        commands = self.commands()
        for lookup in commands[:3]:
            self.assertIn("Name=vpc-id,Values=vpc-0123456789abcdef0", lookup)
        self.assertIn("Name=group-name,Values=intelliconops-wg-sg", commands[1])
        self.assertIn("Name=tag:ManagedBy,Values=IntelliconOps", commands[1])
        self.assertIn("sg-0123456789abcdef0", commands[3])
        rule = json.loads(commands[3][-1])[0]
        self.assertEqual("-1", rule["IpProtocol"])
        self.assertEqual([SUBNET], [item["CidrIp"] for item in rule["IpRanges"]])
        self.assertIn("eni-0123456789abcdef0", commands[5])

    def test_enable_accepts_a_rule_that_already_exists(self):
        self.run.side_effect = [
            done(stdout="rtb-0123456789abcdef0\n"),
            done(stdout="sg-0123456789abcdef0\n"),
            done(stdout="eni-0123456789abcdef0\n"),
            done(254, stderr="An error occurred (InvalidPermission.Duplicate)"),
            done(),
        ]

        ok, message = _apply_aws_nat_route(True, CONFIG, self.credentials, SUBNET)

        self.assertTrue(ok, message)

    def test_enable_withdraws_its_new_rule_when_the_route_cannot_be_set(self):
        self.run.side_effect = [
            done(stdout="rtb-0123456789abcdef0\n"),
            done(stdout="sg-0123456789abcdef0\n"),
            done(stdout="eni-0123456789abcdef0\n"),
            done(),
            done(254, stderr="RouteAlreadyExists"),
            done(254, stderr="UnauthorizedOperation: ec2:ReplaceRoute"),
            done(),
        ]

        ok, message = _apply_aws_nat_route(True, CONFIG, self.credentials, SUBNET)

        self.assertFalse(ok)
        self.assertIn("UnauthorizedOperation", message)
        self.assertEqual("revoke-security-group-ingress", self.operations()[-1])

    def test_disable_removes_the_route_and_the_router_group_rule(self):
        self.run.side_effect = [
            done(stdout="rtb-0123456789abcdef0\n"),
            done(stdout="sg-0123456789abcdef0\n"),
            done(),
            done(),
        ]

        ok, message = _apply_aws_nat_route(False, CONFIG, self.credentials, SUBNET)

        self.assertTrue(ok, message)
        self.assertEqual([
            "describe-route-tables", "describe-security-groups", "delete-route", "revoke-security-group-ingress",
        ], self.operations())
        self.assertEqual(
            [{"IpProtocol": "-1", "IpRanges": [{"CidrIp": SUBNET}]}],
            json.loads(self.commands()[3][-1]),
        )

    def test_permission_failure_is_reported_instead_of_claiming_a_resource_is_missing(self):
        self.run.return_value = done(254, stderr="AccessDenied: ec2:DescribeRouteTables")

        ok, message = _apply_aws_nat_route(True, CONFIG, self.credentials, SUBNET)

        self.assertFalse(ok)
        self.assertIn("AccessDenied", message)
        self.assertIn("private route-table lookup", message)


class AwsWorkloadNatIdentityTests(unittest.TestCase):
    @patch("intelliconops_worker.main.subprocess.run")
    def test_missing_account_role_fails_closed_instead_of_using_an_ambient_profile(self, run):
        ok, message = _apply_aws_nat_route(True, CONFIG, Credentials(), SUBNET)

        self.assertFalse(ok)
        self.assertIn("Roles Anywhere", message)
        run.assert_not_called()


class RouterNatIptablesTests(unittest.TestCase):
    @patch("intelliconops_worker.main._ssh_router")
    def test_status_uses_the_router_default_uplink_instead_of_eth0(self, ssh_router):
        ssh_router.return_value = done(stdout="NAT_ACTIVE\n")

        self.assertTrue(_check_nat_iptables("10.99.1.2", "ubuntu", SUBNET))

        script = ssh_router.call_args.args[2]
        self.assertIn("route show default", script)
        self.assertIn('-o "$UPLINK"', script)
        self.assertNotIn("-o eth0", script)

    @patch("intelliconops_worker.main.subprocess.run")
    def test_router_script_is_passed_as_one_quoted_remote_shell_argument(self, run):
        run.return_value = done()
        script = "UPLINK=$(ip route); echo '$UPLINK'"

        _ssh_router("10.99.1.2", "ubuntu", script)

        command = run.call_args.args[0]
        self.assertEqual(["sudo", "bash", "-c"], command[-4:-1])
        self.assertNotEqual(script, command[-1])
        self.assertIn("UPLINK=", command[-1])


if __name__ == "__main__":
    unittest.main()
