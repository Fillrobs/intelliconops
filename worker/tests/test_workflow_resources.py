import unittest

from intelliconops_worker.workflow_resources import ResourceLedger


class ResourceLedgerTest(unittest.TestCase):
    def test_updates_state_without_losing_job_ownership(self) -> None:
        ledger = ResourceLedger("azure")
        ledger.record("network_interface", "web-nic", "/nic/1", "network", "creating", True)
        ledger.record("network_interface", "web-nic", "/nic/1", "network", "reused", False)

        resources = ledger.snapshot()

        self.assertEqual(1, len(resources))
        self.assertEqual("reused", resources[0]["status"])
        self.assertTrue(resources[0]["created_by_job"])

    def test_keeps_distinct_resource_types(self) -> None:
        ledger = ResourceLedger("azure")
        ledger.record("virtual_machine", "web-01", "/vm/1", "compute", "creating", True)
        ledger.record("managed_disk", "web-01-osdisk", "/disk/1", "storage", "created", True)

        self.assertEqual(2, len(ledger.snapshot()))


if __name__ == "__main__":
    unittest.main()
