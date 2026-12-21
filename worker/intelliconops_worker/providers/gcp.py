import json as _json
import os
import subprocess
import tempfile
import time
from typing import Any

from intelliconops_worker.models import JobRequest
from intelliconops_worker.providers.base import CloudProvider
from intelliconops_worker.workflow_resources import ResourceLedger

# Ubuntu 24.04 LTS image family in the public GCP project
_GCP_UBUNTU_IMAGE_PROJECT = "ubuntu-os-cloud"
_GCP_UBUNTU_IMAGE_FAMILY = "ubuntu-2404-lts-amd64"


class GcpProvider(CloudProvider):
    """Google Cloud Compute Engine provider using the gcloud CLI."""

    def __init__(self, job: Any):
        credentials = job.credentials
        self.project_id: str = credentials.gcp_project_id or ""
        self.region: str = (
            getattr(getattr(job, "vm", None), "region", None)
            or getattr(job, "location", None)
            or "europe-west2"
        )
        self._key_file: str | None = None
        self._config_dir: str | None = None
        self.resource_ledger = ResourceLedger("gcp")

        if not self.project_id:
            raise ValueError("GCP credentials missing: gcp_project_id")

        key_content = credentials.gcp_service_account_key
        if key_content:
            # Write key to an isolated temp file and gcloud config dir.
            # gcloud CLI authenticates via activate-service-account, not GOOGLE_APPLICATION_CREDENTIALS.
            key_handle = tempfile.NamedTemporaryFile(
                mode="w", suffix=".json", delete=False, prefix="gcpkey_"
            )
            key_handle.write(key_content)
            key_handle.flush()
            key_handle.close()
            self._key_file = key_handle.name

            self._config_dir = tempfile.mkdtemp(prefix="gcloud_cfg_")
            env = {**os.environ, "CLOUDSDK_CONFIG": self._config_dir}
            activate = subprocess.run(
                ["gcloud", "auth", "activate-service-account", f"--key-file={self._key_file}"],
                capture_output=True, text=True, timeout=30, env=env,
            )
            if activate.returncode != 0:
                raise ValueError(
                    f"GCP service account activation failed: {activate.stderr.strip() or activate.stdout.strip()}"
                )

    def __del__(self) -> None:
        if self._key_file and os.path.exists(self._key_file):
            try:
                os.unlink(self._key_file)
            except OSError:
                pass
        if self._config_dir and os.path.exists(self._config_dir):
            try:
                import shutil
                shutil.rmtree(self._config_dir, ignore_errors=True)
            except Exception:
                pass

    def _gcloud(self, *args: str, timeout: int = 120) -> subprocess.CompletedProcess:
        env = os.environ.copy()
        if self._config_dir:
            env["CLOUDSDK_CONFIG"] = self._config_dir

        cmd = ["gcloud", "--project", self.project_id, "--format", "json", *args]
        return subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, env=env)

    def _gcloud_json(self, *args: str, timeout: int = 120) -> Any:
        r = self._gcloud(*args, timeout=timeout)
        if r.returncode != 0:
            raise RuntimeError(
                f"gcloud {' '.join(args[:3])} failed: {r.stderr.strip() or r.stdout.strip()}"
            )
        return _json.loads(r.stdout) if r.stdout.strip() else {}

    def _zone(self, zone_override: str | None = None) -> str:
        """Return the zone to use, defaulting to region-a."""
        return zone_override or f"{self.region}-a"

    def execute(self, job: JobRequest) -> dict[str, Any]:
        zone = self._zone((job.vm.network or {}).get("zone"))

        if job.action == "create":
            return self._create(job)
        if job.action == "compensate":
            return self._compensate(job)

        instance_name = job.vm.name
        if job.action == "start":
            self._gcloud("compute", "instances", "start", instance_name, f"--zone={zone}", timeout=120)
            self._wait_state(instance_name, "RUNNING", zone)
        elif job.action == "stop":
            self._gcloud("compute", "instances", "stop", instance_name, f"--zone={zone}", timeout=120)
            self._wait_state(instance_name, "TERMINATED", zone)
        elif job.action == "restart":
            self._gcloud("compute", "instances", "reset", instance_name, f"--zone={zone}", timeout=120)
            self._wait_state(instance_name, "RUNNING", zone)
        elif job.action == "delete":
            self._gcloud(
                "compute", "instances", "delete", instance_name,
                f"--zone={zone}", "--quiet", "--delete-disks=all", timeout=300,
            )
            self.resource_ledger.record(
                "instance", instance_name, instance_name, "compute", "deleted", True
            )
            return {"external_id": job.vm.external_id, "status": "deleted", "provider": "gcp"}

        return self._state(job, instance_name, zone)

    def _create(self, job: JobRequest) -> dict[str, Any]:
        network = job.vm.network or {}
        subnet = network.get("subnet_id")  # VPC subnet name or self-link
        zone = self._zone(network.get("zone"))
        machine_type = job.vm.size or "e2-small"
        disk_gb = job.vm.os_disk_gb or 20
        public_ip = bool(network.get("public_ip"))
        name = job.vm.name

        # Resolve image: allow explicit image name or default to Ubuntu LTS family
        image_arg: list[str]
        if job.vm.image and "/" in job.vm.image:
            # Explicit self-link
            image_arg = [f"--image={job.vm.image}"]
        else:
            image_name = job.vm.image if job.vm.image else ""
            if image_name.startswith("projects/"):
                image_arg = [f"--image={image_name}"]
            else:
                image_arg = [
                    f"--image-family={image_name or _GCP_UBUNTU_IMAGE_FAMILY}",
                    f"--image-project={_GCP_UBUNTU_IMAGE_PROJECT}",
                ]

        cmd = [
            "compute", "instances", "create", name,
            f"--zone={zone}",
            f"--machine-type={machine_type}",
            f"--boot-disk-size={disk_gb}GB",
            "--boot-disk-type=pd-balanced",
            f"--labels=managed-by=intelliconops,intelliconops-job-id={job.job_id}",
            *image_arg,
        ]

        # Build metadata: managed-by tag + automation SSH key (single --metadata flag)
        metadata = "managed-by=intelliconops"
        ssh_pub_path = "/workspace/ssh/automation_ed25519.pub"
        if os.path.exists(ssh_pub_path):
            with open(ssh_pub_path) as f:
                pub_key = f.read().strip()
            metadata += f",ssh-keys=intelliconops:{pub_key}"
        cmd.append(f"--metadata={metadata}")

        if subnet:
            cmd.append(f"--subnet={subnet}")

        if not public_ip:
            cmd.append("--no-address")

        instance_id = f"projects/{self.project_id}/zones/{zone}/instances/{name}"
        self.resource_ledger.record(
            "instance", name, instance_id, "compute", "creating", True
        )

        result = self._gcloud(*cmd, timeout=300)
        if result.returncode != 0:
            raise RuntimeError(
                f"GCP instance creation failed: {result.stderr.strip() or result.stdout.strip()}"
            )

        self._wait_state(name, "RUNNING", zone)
        self.resource_ledger.record(
            "instance", name, instance_id, "compute", "created", True
        )

        state = self._state(job, name, zone)
        return state

    def _state(self, job: JobRequest, name: str, zone: str) -> dict[str, Any]:
        try:
            instance = self._gcloud_json("compute", "instances", "describe", name, f"--zone={zone}", timeout=30)
        except RuntimeError:
            return {
                "external_id": job.vm.external_id or name,
                "status": "unknown",
                "private_ip": None,
                "public_ip": None,
                "provider": "gcp",
            }

        status = instance.get("status", "UNKNOWN").lower()
        if status == "running":
            status = "running"
        elif status in ("terminated", "stopped"):
            status = "stopped"

        private_ip: str | None = None
        public_ip: str | None = None
        for iface in instance.get("networkInterfaces", []):
            private_ip = private_ip or iface.get("networkIP")
            for ac in iface.get("accessConfigs", []):
                public_ip = public_ip or ac.get("natIP")

        self_link = instance.get("selfLink", name)
        return {
            "external_id": self_link,
            "status": status,
            "private_ip": private_ip,
            "public_ip": public_ip,
            "provider": "gcp",
        }

    def _wait_state(self, name: str, target: str, zone: str, timeout: int = 300) -> None:
        deadline = time.monotonic() + timeout
        while time.monotonic() < deadline:
            try:
                r = self._gcloud_json(
                    "compute", "instances", "describe", name, f"--zone={zone}", timeout=15
                )
                if r.get("status", "").upper() == target.upper():
                    return
            except RuntimeError:
                pass
            time.sleep(5)
        raise TimeoutError(f"GCP instance '{name}' did not reach state '{target}' within {timeout}s.")

    def vm_exists(self, name: str, zone: str) -> bool:
        r = self._gcloud("compute", "instances", "describe", name, f"--zone={zone}", timeout=15)
        return r.returncode == 0

    def _compensate(self, job: JobRequest) -> dict[str, Any]:
        resources = job.compensate_resources or []
        owned = [r for r in resources if r.get("created_by_job")]
        if not owned:
            return {
                "status": "no_compensation_needed",
                "provider": "gcp",
                "message": "No resources were created by this job.",
            }

        deleted: list[str] = []
        failed_cleanup: list[dict[str, Any]] = []

        for resource in owned:
            if resource.get("resource_type") != "instance":
                continue
            name = resource.get("name", "")
            zone = resource.get("metadata", {}).get("zone", f"{self.region}-a")
            try:
                self._gcloud(
                    "compute", "instances", "delete", name,
                    f"--zone={zone}", "--quiet", timeout=120,
                )
                deleted.append(f"instance:{name}")
            except Exception as exc:
                failed_cleanup.append({"resource_type": "instance", "name": name, "error": str(exc)})

        outcome: dict[str, Any] = {
            "status": "compensated",
            "provider": "gcp",
            "deleted": deleted,
        }
        if failed_cleanup:
            outcome["failed_cleanup"] = failed_cleanup
            outcome["status"] = "compensated_with_errors"
        return outcome

    def vm_sizes(self, location: str, zone: str | None = None) -> list[dict[str, Any]]:
        """Return available machine types for a region/zone."""
        target_zone = zone or f"{location}-a"
        try:
            machine_types = self._gcloud_json(
                "compute", "machine-types", "list",
                f"--zones={target_zone}",
                "--filter=NOT name~'^custom'",
                "--sort-by=name",
                timeout=60,
            )
        except RuntimeError:
            return []

        sizes = []
        for mt in machine_types if isinstance(machine_types, list) else []:
            name = mt.get("name", "")
            if not name:
                continue
            vcpus = mt.get("guestCpus", 0)
            memory_mb = mt.get("memoryMb", 0)
            family = name.split("-")[0] if "-" in name else name
            sizes.append({
                "name": name,
                "family": family,
                "vcpus": vcpus,
                "memory_gb": round(memory_mb / 1024, 2) if memory_mb else None,
                "zones": [target_zone],
            })
        return sizes

    def preflight(self, request: Any) -> list[dict[str, Any]]:
        """Run pre-build validation checks for GCP."""
        checks: list[dict[str, Any]] = []

        def check(key: str, label: str, operation: Any) -> None:
            try:
                status, message, details = operation()
            except Exception as exception:
                checks.append({
                    "key": key,
                    "label": label,
                    "status": "fail",
                    "message": str(exception),
                    "details": {"code": type(exception).__name__},
                })
                return
            checks.append({
                "key": key, "label": label, "status": status,
                "message": message, "details": details,
            })

        zone = self._zone(request.zone)

        # 1. Credentials / project access
        def creds_check() -> tuple[str, str, dict[str, Any]]:
            # Use a lightweight Compute Engine API check (not cloudresourcemanager)
            # because the Cloud Resource Manager API may not be enabled on the project.
            try:
                self._gcloud_json(
                    "compute", "regions", "describe", self.region, timeout=30,
                )
            except RuntimeError as exc:
                return (
                    "fail",
                    f"Cannot access region {self.region} in project {self.project_id}: {exc}",
                    {},
                )
            # Also try to describe the project for a richer confirmation, but
            # don't fail if cloudresourcemanager API isn't enabled.
            try:
                self._gcloud_json("projects", "describe", self.project_id, timeout=15)
                return "pass", f"Authenticated to project {self.project_id}, region {self.region}.", {}
            except RuntimeError:
                return (
                    "warning",
                    f"Compute Engine access confirmed for {self.region}, but the Cloud Resource Manager API "
                    f"is not enabled on project {self.project_id}. Enable it for full project metadata access.",
                    {},
                )

        check("credentials", "Project access", creds_check)

        # 2. Machine type
        def machine_type_check() -> tuple[str, str, dict[str, Any]]:
            try:
                self._gcloud_json(
                    "compute", "machine-types", "describe", request.size,
                    f"--zone={zone}", timeout=30,
                )
            except RuntimeError:
                return "fail", f"Machine type {request.size} not found in zone {zone}.", {"zone": zone}
            return "pass", f"Machine type {request.size} is available in {zone}.", {"zone": zone}

        check("machine_type", "Machine type", machine_type_check)

        # 3. Image family
        def image_check() -> tuple[str, str, dict[str, Any]]:
            image_name = request.image or _GCP_UBUNTU_IMAGE_FAMILY
            image_project = _GCP_UBUNTU_IMAGE_PROJECT
            # If image looks like a self-link path, parse project/family from it
            if image_name.startswith("projects/"):
                parts = image_name.split("/")
                if len(parts) >= 4:
                    image_project = parts[1]
                    if parts[2] == "global" and parts[3] in ("images", "imageFamilies"):
                        image_name = parts[-1]
            try:
                self._gcloud_json(
                    "compute", "images", "describe-from-family", image_name,
                    f"--project={image_project}", timeout=30,
                )
            except RuntimeError:
                return (
                    "fail",
                    f"Image family '{image_name}' not found in project '{image_project}'.",
                    {"image_project": image_project},
                )
            return "pass", f"Image family '{image_name}' resolves in project '{image_project}'.", {"image_project": image_project}

        check("image", "Image", image_check)

        # 4. Subnet (optional)
        def subnet_check() -> tuple[str, str, dict[str, Any]]:
            subnet = request.subnet_id
            if not subnet:
                return "pass", "No subnet specified — the default VPC subnet will be used.", {}
            subnet_name = subnet.rstrip("/").rsplit("/", 1)[-1]
            try:
                self._gcloud_json(
                    "compute", "networks", "subnets", "describe", subnet_name,
                    f"--region={self.region}", timeout=30,
                )
            except RuntimeError:
                return (
                    "fail",
                    f"Subnet '{subnet_name}' not found in region {self.region}.",
                    {"region": self.region},
                )
            return "pass", f"Subnet '{subnet_name}' exists in region {self.region}.", {"region": self.region}

        check("subnet", "Subnet", subnet_check)

        # 5. Compute quota
        def quota_check() -> tuple[str, str, dict[str, Any]]:
            try:
                quotas = self._gcloud_json(
                    "compute", "regions", "describe", self.region,
                    "--format=json(quotas)", timeout=30,
                )
            except RuntimeError:
                return "warning", "Could not verify compute quota.", {}

            quota_list = quotas.get("quotas", []) if isinstance(quotas, dict) else []
            # Look for INSTANCES (total) and CPUS quota
            instances_quota = next(
                (q for q in quota_list if q.get("metric") == "INSTANCES"), None
            )
            cpus_quota = next(
                (q for q in quota_list if q.get("metric") == "CPUS"), None
            )

            details: dict[str, Any] = {}
            warnings: list[str] = []

            if instances_quota:
                limit = float(instances_quota.get("limit", 0))
                usage = float(instances_quota.get("usage", 0))
                details["instances"] = {"limit": limit, "usage": usage, "available": max(0, limit - usage)}
                if usage >= limit:
                    warnings.append("Instance quota exhausted.")

            if cpus_quota:
                limit = float(cpus_quota.get("limit", 0))
                usage = float(cpus_quota.get("usage", 0))
                details["cpus"] = {"limit": limit, "usage": usage, "available": max(0, limit - usage)}
                if usage >= limit:
                    warnings.append("CPU quota exhausted.")

            if warnings:
                return "fail", " ".join(warnings), details
            return "pass", "Compute quota is sufficient.", details

        check("quota", "Compute quota", quota_check)

        return checks

    def discover(self) -> dict[str, Any]:
        """Discover all Compute Engine instances in the project."""
        discovered: list[dict[str, Any]] = []

        try:
            instances = self._gcloud_json(
                "compute", "instances", "list", "--format=json", timeout=120
            )
        except RuntimeError as exc:
            return {
                "ok": False,
                "resources": [],
                "resource_groups_scanned": 0,
                "total_discovered": 0,
                "error": str(exc),
            }

        for inst in instances if isinstance(instances, list) else []:
            name = inst.get("name", "")
            zone_url = inst.get("zone", "")
            zone = zone_url.split("/")[-1] if "/" in zone_url else zone_url
            region = "-".join(zone.split("-")[:-1]) if zone else ""
            machine_type_url = inst.get("machineType", "")
            machine_type = machine_type_url.split("/")[-1] if "/" in machine_type_url else machine_type_url

            status = inst.get("status", "UNKNOWN").lower()
            if status == "running":
                status = "running"
            elif status in ("terminated", "stopped"):
                status = "stopped"

            private_ip: str | None = None
            public_ip: str | None = None
            for iface in inst.get("networkInterfaces", []):
                private_ip = private_ip or iface.get("networkIP")
                for ac in iface.get("accessConfigs", []):
                    public_ip = public_ip or ac.get("natIP")

            disk_gb: int | None = None
            for disk in inst.get("disks", []):
                if disk.get("boot"):
                    disk_gb = disk.get("diskSizeGb")
                    if isinstance(disk_gb, str):
                        try:
                            disk_gb = int(disk_gb)
                        except ValueError:
                            disk_gb = None
                    break

            discovered.append({
                "resource_type": "virtual_machine",
                "external_id": inst.get("selfLink", name),
                "name": name,
                "resource_group": self.project_id,
                "region": region,
                "status": status,
                "size": machine_type,
                "image": None,
                "os_disk_gb": disk_gb,
                "private_ip": private_ip,
                "public_ip": public_ip,
                "tags": inst.get("labels", {}),
                "raw": None,
            })

        return {
            "ok": True,
            "resources": discovered,
            "resource_groups_scanned": 1,
            "total_discovered": len(discovered),
        }
