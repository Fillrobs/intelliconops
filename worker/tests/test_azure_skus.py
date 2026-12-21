import unittest
from types import SimpleNamespace

from intelliconops_worker.providers.azure_skus import available_vm_sizes


def sku(name, *, resource_type="virtualMachines", restrictions=None, zones=None):
    return SimpleNamespace(
        name=name,
        resource_type=resource_type,
        family="standardDsv3Family",
        locations=["uksouth"],
        location_info=[SimpleNamespace(location="uksouth", zones=zones or ["1", "2", "3"])],
        restrictions=restrictions or [],
        capabilities=[
            SimpleNamespace(name="vCPUs", value="2"),
            SimpleNamespace(name="MemoryGB", value="8"),
        ],
    )


def restriction(kind, *, locations=None, zones=None):
    return SimpleNamespace(
        type=kind,
        values=locations or [],
        restriction_info=SimpleNamespace(locations=locations or [], zones=zones or []),
        reason_code="NotAvailableForSubscription",
    )


class AzureSkuFilterTest(unittest.TestCase):
    def test_excludes_location_restrictions_and_non_vm_skus(self):
        sizes = available_vm_sizes([
            sku("Standard_B2s", restrictions=[restriction("Location", locations=["uksouth"])]),
            sku("Standard_D2s_v3"),
            sku("StandardSSD_LRS", resource_type="disks"),
        ], "uksouth")

        self.assertEqual(["Standard_D2s_v3"], [size["name"] for size in sizes])
        self.assertEqual(2, sizes[0]["vcpus"])
        self.assertEqual(8, sizes[0]["memory_gb"])

    def test_filters_a_requested_zone_and_reports_remaining_zones(self):
        restricted = sku(
            "Standard_D2s_v3",
            restrictions=[restriction("Zone", locations=["uksouth"], zones=["1"])],
        )

        self.assertEqual([], available_vm_sizes([restricted], "uksouth", "1"))
        sizes = available_vm_sizes([restricted], "uksouth", "2")
        self.assertEqual(["2", "3"], sizes[0]["zones"])

    def test_keeps_regionally_available_sku_when_only_one_zone_is_restricted(self):
        restricted = sku(
            "Standard_D2s_v3",
            restrictions=[restriction("Zone", locations=["uksouth"], zones=["1"])],
        )

        self.assertEqual(["Standard_D2s_v3"], [
            size["name"] for size in available_vm_sizes([restricted], "uksouth")
        ])


if __name__ == "__main__":
    unittest.main()
