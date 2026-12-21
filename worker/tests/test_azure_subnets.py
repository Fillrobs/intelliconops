import unittest
from types import SimpleNamespace

from intelliconops_worker.providers.azure import AzureProvider


class AzureSubnetListTest(unittest.TestCase):
    def test_filters_gateway_and_other_region_subnets(self) -> None:
        provider = AzureProvider.__new__(AzureProvider)
        provider.resources = SimpleNamespace(
            resource_groups=SimpleNamespace(list=lambda: [SimpleNamespace(name="rg-network")])
        )
        south = SimpleNamespace(
            name="vnet-south",
            location="uksouth",
            subnets=[
                SimpleNamespace(
                    id="/subscriptions/sub/resourceGroups/rg-network/providers/Microsoft.Network/virtualNetworks/vnet-south/subnets/workloads",
                    name="workloads",
                    address_prefix="10.20.1.0/24",
                ),
                SimpleNamespace(
                    id="/subscriptions/sub/resourceGroups/rg-network/providers/Microsoft.Network/virtualNetworks/vnet-south/subnets/GatewaySubnet",
                    name="GatewaySubnet",
                    address_prefix="10.20.255.0/27",
                ),
            ],
        )
        west = SimpleNamespace(
            name="vnet-west", location="ukwest",
            subnets=[SimpleNamespace(id="/subnets/west", name="west", address_prefix="10.30.1.0/24")],
        )
        provider.network = SimpleNamespace(
            virtual_networks=SimpleNamespace(list=lambda _resource_group: [south, west])
        )

        result = provider.list_subnets("uksouth")

        self.assertTrue(result["ok"])
        self.assertEqual(["workloads"], [subnet["name"] for subnet in result["subnets"]])
        self.assertEqual("uksouth", result["subnets"][0]["region"])


if __name__ == "__main__":
    unittest.main()
