import unittest

from intelliconops_worker.models import Credentials, JobRequest, VmSpec
from intelliconops_worker.providers.mock import MockProvider


class CompensateTest(unittest.TestCase):
    def _job(self, action: str = "compensate", compensate_resources: list[dict] | None = None) -> JobRequest:
        return JobRequest(
            job_id=1,
            action=action,
            provider="mock",
            credentials=Credentials(),
            vm=VmSpec(
                name="compensate-test",
                region="uksouth",
                resource_group="rg-test",
                size="Standard_D2s_v3",
                image="Canonical:ubuntu-24_04-lts:server:latest",
                os_disk_gb=32,
            ),
            compensate_resources=compensate_resources,
        )

    def test_compensate_deletes_owned_resources(self) -> None:
        resources = [
            {
                "provider": "mock",
                "resource_type": "virtual_machine",
                "name": "web-01",
                "resource_id": "/mock/rg-test/web-01",
                "phase": "compute",
                "status": "creating",
                "created_by_job": True,
                "metadata": {},
            },
            {
                "provider": "mock",
                "resource_type": "network_interface",
                "name": "web-01-nic",
                "resource_id": "/mock/rg-test/web-01-nic",
                "phase": "network",
                "status": "created",
                "created_by_job": True,
                "metadata": {},
            },
            {
                "provider": "mock",
                "resource_type": "resource_group",
                "name": "rg-test",
                "resource_id": "/mock/rg-test",
                "phase": "placement",
                "status": "reused",
                "created_by_job": False,
                "metadata": {},
            },
        ]
        provider = MockProvider()
        result = provider.execute(self._job(compensate_resources=resources))

        self.assertEqual("compensated", result["status"])
        self.assertEqual("mock", result["provider"])
        self.assertIn("virtual_machine:web-01", result["deleted"])
        self.assertIn("network_interface:web-01-nic", result["deleted"])

        ledger = provider.resource_ledger.snapshot()
        self.assertEqual(2, len(ledger))
        for entry in ledger:
            self.assertEqual("deleted", entry["status"])

    def test_compensate_skips_unowned_resources(self) -> None:
        resources = [
            {
                "provider": "mock",
                "resource_type": "resource_group",
                "name": "rg-shared",
                "resource_id": "/mock/rg-shared",
                "phase": "placement",
                "status": "reused",
                "created_by_job": False,
                "metadata": {},
            },
        ]
        provider = MockProvider()
        result = provider.execute(self._job(compensate_resources=resources))

        self.assertEqual(0, len(provider.resource_ledger.snapshot()))

    def test_compensate_with_empty_resources_returns_noop(self) -> None:
        provider = MockProvider()
        result = provider.execute(self._job(compensate_resources=[]))

        self.assertIn("deleted", result)
        self.assertEqual([], result["deleted"])
        self.assertEqual(0, len(provider.resource_ledger.snapshot()))

    def test_compensate_produces_resource_ledger(self) -> None:
        resources = [
            {
                "provider": "mock",
                "resource_type": "public_ip",
                "name": "web-01-pip",
                "resource_id": "/mock/rg-test/web-01-pip",
                "phase": "network",
                "status": "created",
                "created_by_job": True,
                "metadata": {"ip_address": "192.0.2.10"},
            },
        ]
        provider = MockProvider()
        provider.execute(self._job(compensate_resources=resources))

        ledger = provider.resource_ledger.snapshot()
        self.assertEqual(1, len(ledger))
        self.assertEqual("public_ip", ledger[0]["resource_type"])
        self.assertEqual("deleted", ledger[0]["status"])
        self.assertTrue(ledger[0]["created_by_job"])


if __name__ == "__main__":
    unittest.main()
