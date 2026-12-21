import hashlib
import time
from typing import Any

from intelliconops_worker.models import JobRequest
from intelliconops_worker.providers.base import CloudProvider
from intelliconops_worker.workflow_resources import ResourceLedger


class MockProvider(CloudProvider):
    """Deterministic local provider: no network or cloud changes."""

    def execute(self, job: JobRequest) -> dict[str, Any]:
        self.resource_ledger = ResourceLedger("mock")
        time.sleep(0.15)
        octet = int(hashlib.sha256(job.vm.name.encode()).hexdigest()[:2], 16) % 240 + 10
        status = {
            "create": "running",
            "start": "running",
            "stop": "stopped",
            "restart": "running",
            "delete": "deleted",
            "sync": "running",
            "compensate": "compensated",
        }[job.action]
        external_id = job.vm.external_id or f"/mock/{job.vm.resource_group}/{job.vm.name}"
        if job.action == "create":
            self.resource_ledger.record(
                "virtual_machine", job.vm.name, external_id, "compute", "created", True,
                {"simulated": True},
            )
        elif job.action == "compensate":
            resources = job.compensate_resources or []
            owned = [r for r in resources if r.get("created_by_job")]
            deleted: list[str] = []
            for resource in owned:
                name = resource.get("name", "unknown")
                rtype = resource.get("resource_type", "unknown")
                rid = resource.get("resource_id", "")
                self.resource_ledger.record(rtype, name, rid, "cleanup", "deleted", True)
                deleted.append(f"{rtype}:{name}")
            return {
                "status": "compensated",
                "provider": "mock",
                "deleted": deleted,
                "simulated": True,
            }
        return {
            "external_id": external_id,
            "status": status,
            "private_ip": f"10.42.0.{octet}",
            "public_ip": f"192.0.2.{octet}" if (job.vm.network or {}).get("public_ip") else None,
            "provider": "mock",
            "simulated": True,
        }
