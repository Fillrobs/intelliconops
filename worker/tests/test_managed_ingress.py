import unittest

from intelliconops_worker.models import Credentials, JobRequest, VmSpec
from intelliconops_worker.providers.azure import AzureProvider
from intelliconops_worker.workflow_resources import ResourceLedger


class ManagedIngressTest(unittest.TestCase):
    def test_validates_supported_scoped_ingress(self) -> None:
        rules = AzureProvider._validated_managed_ingress({
            "ingress": [
                {"name": "http", "protocol": "tcp", "port": 80, "source": "Internet"},
                {"name": "admin", "protocol": "tcp", "port": 8443, "source": "198.51.100.4/32"},
            ]
        })

        self.assertEqual([80, 8443], [rule["port"] for rule in rules])

    def test_rejects_unbounded_or_invalid_ingress(self) -> None:
        with self.assertRaisesRegex(ValueError, "IPv4 CIDR"):
            AzureProvider._validated_managed_ingress({
                "ingress": [{"name": "http", "protocol": "tcp", "port": 80, "source": "*"}]
            })
        with self.assertRaisesRegex(ValueError, "TCP ports"):
            AzureProvider._validated_managed_ingress({
                "ingress": [{"name": "http", "protocol": "udp", "port": 80, "source": "Internet"}]
            })

    def test_rule_names_are_vm_scoped_and_priorities_skip_existing_values(self) -> None:
        self.assertEqual("iops-web-01-http", AzureProvider._managed_ingress_rule_name("web-01", "http"))
        self.assertEqual(202, AzureProvider._next_nsg_priority({200, 201}))

    def test_applies_subnet_rule_to_only_the_created_vm_private_ip(self) -> None:
        class Poller:
            def result(self):
                return None

        class SecurityRules:
            calls = []

            def list(self, resource_group, nsg_name):
                return [type("Rule", (), {"name": "AllowSsh", "priority": 110})()]

            def begin_create_or_update(self, resource_group, nsg_name, rule_name, payload):
                self.calls.append((resource_group, nsg_name, rule_name, payload))
                return Poller()

        nsg_id = "/subscriptions/sub/resourceGroups/rg-net/providers/Microsoft.Network/networkSecurityGroups/workload-nsg"
        subnet = type("Subnet", (), {"network_security_group": type("Ref", (), {"id": nsg_id})()})()
        network = type("Network", (), {
            "subnets": type("Subnets", (), {"get": lambda self, *args: subnet})(),
            "security_rules": SecurityRules(),
        })()
        provider = AzureProvider.__new__(AzureProvider)
        provider.network = network
        provider.resource_ledger = ResourceLedger("azure")
        job = JobRequest(
            job_id=7,
            action="create",
            provider="azure",
            credentials=Credentials(),
            vm=VmSpec(
                name="web-01",
                region="uksouth",
                resource_group="rg-app",
                size="Standard_B2s",
                image="Canonical:ubuntu-24_04-lts:server:latest",
                os_disk_gb=32,
                network={
                    "public_ip": True,
                    "ingress": [{"name": "http", "protocol": "tcp", "port": 80, "source": "Internet"}],
                },
            ),
        )
        nic = type("Nic", (), {
            "ip_configurations": [type("IpConfig", (), {"private_ip_address": "10.0.0.25"})()]
        })()

        provider._apply_managed_ingress(job, nic, {
            "resource_group": "rg-net", "vnet": "workload", "subnet": "default",
        })

        _, _, rule_name, payload = network.security_rules.calls[0]
        self.assertEqual("iops-web-01-http", rule_name)
        self.assertEqual("10.0.0.25/32", payload["destination_address_prefix"])
        self.assertEqual("Internet", payload["source_address_prefix"])
        self.assertEqual("80", payload["destination_port_range"])
        self.assertEqual(200, payload["priority"])


if __name__ == "__main__":
    unittest.main()
