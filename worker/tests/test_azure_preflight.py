import unittest
from types import SimpleNamespace

from intelliconops_worker.providers.azure_preflight import (
    actions_allowed,
    outbound_access_evidence,
    parse_image_urn,
    parse_subnet_id,
    quota_evidence,
)


class AzurePreflightHelpersTest(unittest.TestCase):
    def test_parses_image_and_subnet_identifiers(self) -> None:
        self.assertEqual(
            ("Canonical", "ubuntu-24_04-lts", "server", "latest"),
            parse_image_urn("Canonical:ubuntu-24_04-lts:server:latest"),
        )
        subnet = parse_subnet_id(
            "/subscriptions/sub/resourceGroups/net/providers/Microsoft.Network/"
            "virtualNetworks/core/subnets/default"
        )
        self.assertEqual("sub", subnet["subscription"])
        self.assertEqual("core", subnet["vnet"])

    def test_rejects_malformed_identifiers(self) -> None:
        with self.assertRaises(ValueError):
            parse_image_urn("ubuntu")
        with self.assertRaises(ValueError):
            parse_subnet_id("/subscriptions/sub/subnets/default")

    def test_quota_requires_both_regional_and_family_capacity(self) -> None:
        usages = [
            self.usage("cores", 8, 20),
            self.usage("standardDSv3Family", 3, 4),
        ]
        evidence = quota_evidence(usages, "standardDSv3Family", 2)
        self.assertFalse(evidence["passes"])
        self.assertEqual(1, evidence["family_quota"]["available"])

    def test_permissions_honour_wildcards_and_not_actions(self) -> None:
        permissions = [SimpleNamespace(
            actions=["Microsoft.Compute/*", "Microsoft.Network/*"],
            not_actions=["Microsoft.Network/publicIPAddresses/write"],
        )]
        allowed, missing = actions_allowed(permissions, [
            "Microsoft.Compute/virtualMachines/write",
            "Microsoft.Network/networkInterfaces/write",
            "Microsoft.Network/publicIPAddresses/write",
        ])
        self.assertFalse(allowed)
        self.assertEqual(["Microsoft.Network/publicIPAddresses/write"], missing)

    def test_private_subnet_requires_explicit_outbound_access(self) -> None:
        private_subnet = SimpleNamespace(default_outbound_access=False, nat_gateway=None)
        self.assertEqual("fail", outbound_access_evidence(private_subnet, False)[0])
        self.assertEqual("pass", outbound_access_evidence(private_subnet, True)[0])

        nat_subnet = SimpleNamespace(
            default_outbound_access=False,
            nat_gateway=SimpleNamespace(id="/subscriptions/sub/resourceGroups/rg/providers/Microsoft.Network/natGateways/workload"),
        )
        status, message, details = outbound_access_evidence(nat_subnet, False)
        self.assertEqual("pass", status)
        self.assertIn("NAT Gateway", message)
        self.assertTrue(details["nat_gateway_id"].endswith("/workload"))

    @staticmethod
    def usage(name: str, current: int, limit: int) -> SimpleNamespace:
        return SimpleNamespace(
            name=SimpleNamespace(value=name),
            current_value=current,
            limit=limit,
        )


if __name__ == "__main__":
    unittest.main()
