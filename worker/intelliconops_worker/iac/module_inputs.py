from __future__ import annotations

import os
import re
from pathlib import Path
from typing import Any

from intelliconops_worker.iac.module_catalog import ModuleCatalogError


_AWS_INSTANCE_TYPES = {
    "t4g.nano", "t4g.micro", "t4g.small", "t4g.medium",
    "t3.nano", "t3.micro", "t3.small",
}
_AWS_REGION = re.compile(r"^[a-z]{2}(?:-gov)?-[a-z]+-\d$")
_AWS_RESOURCE_ID = re.compile(r"^(?:subnet|sg)-[a-f0-9]{8,17}$")
_AWS_NAME = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_.-]{1,126}[A-Za-z0-9]$")
_TAG_KEY = re.compile(r"^[A-Za-z0-9 _.:/=+@-]{1,128}$")
_AZURE_SIZES = {
    "Standard_B1s", "Standard_B2s", "Standard_B2ms", "Standard_B2ats_v2",
    "Standard_D2s_v3", "Standard_D2s_v4", "Standard_D2s_v5",
}
_AZURE_NAME = re.compile(r"^[a-z][a-z0-9-]{2,62}$")
_AZURE_REGION = re.compile(r"^[a-z0-9]{2,32}$")
_AZURE_RESOURCE_GROUP = re.compile(r"^[A-Za-z0-9_().-]{1,90}$")
_AZURE_SUBNET_ID = re.compile(
    r"^/subscriptions/[^/]+/resourceGroups/[^/]+/providers/Microsoft\.Network/virtualNetworks/[^/]+/subnets/[^/]+$",
    re.IGNORECASE,
)
_GCP_MACHINE_TYPES = {"e2-micro", "e2-small", "e2-medium", "e2-standard-2"}
_GCP_PROJECT = re.compile(r"^[a-z][a-z0-9-]{4,28}[a-z0-9]$")
_GCP_REGION = re.compile(r"^[a-z]+-[a-z0-9]+\d$")
_GCP_NAME = re.compile(r"^[a-z](?:[a-z0-9-]{1,61}[a-z0-9])$")
_GCP_SUBNETWORK = re.compile(
    r"^(?:https://www\.googleapis\.com/compute/(?:v1|beta)/)?"
    r"projects/([a-z][a-z0-9-]{4,28}[a-z0-9])/regions/([a-z0-9-]+)/subnetworks/([a-z][a-z0-9-]{0,62})$"
)
_GCP_SERVICE_ACCOUNT = re.compile(
    r"^[a-z][a-z0-9-]{4,28}[a-z0-9]@[a-z][a-z0-9-]{4,28}[a-z0-9]\.iam\.gserviceaccount\.com$"
)
_GCP_KMS_KEY = re.compile(
    r"^projects/[a-z][a-z0-9-]{4,28}[a-z0-9]/locations/[a-z0-9-]+/"
    r"keyRings/[A-Za-z0-9_-]{1,63}/cryptoKeys/[A-Za-z0-9_-]{1,63}$"
)
_GCP_LABEL_KEY = re.compile(r"^[a-z][a-z0-9_-]{0,62}$")
_GCP_LABEL_VALUE = re.compile(r"^(?:[a-z0-9][a-z0-9_-]{0,62})?$")
_SSH_PUBLIC_KEY = re.compile(r"^(?:ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)) [A-Za-z0-9+/]+={0,3}(?: .*)?$")
_LINUX_USERNAME = re.compile(r"^[a-z_][a-z0-9_-]{0,31}$")


class ModuleInputValidator:
    """Validate and normalize variables for image-controlled modules."""

    def validate(
        self,
        module_key: str,
        module_version: str,
        inputs: dict[str, Any],
        provider: str | None = None,
        subscription_id: str | None = None,
    ) -> dict[str, Any]:
        module_provider = module_key.split("/", 1)[0]
        if module_provider in {"aws", "azure", "gcp"} and provider != module_provider:
            raise ModuleCatalogError(f"The {module_provider.upper()} module requires a matching cloud provider.")
        if module_key in {"core/validation", "core/test-resource"} and module_version == "1.0.0":
            if inputs:
                raise ModuleCatalogError("This controlled module does not accept inputs.")
            return {}
        if module_key == "aws/linux_vm" and module_version == "1.0.0":
            return self._aws_linux_vm(inputs)
        if module_key == "azure/linux_vm" and module_version == "1.0.0":
            return self._azure_linux_vm(inputs, subscription_id)
        if module_key == "gcp/linux_vm" and module_version == "1.0.0":
            return self._gcp_linux_vm(inputs, subscription_id)
        raise ModuleCatalogError("OpenTofu module inputs do not have an approved schema.")

    def _aws_linux_vm(self, inputs: dict[str, Any]) -> dict[str, Any]:
        allowed = {
            "region", "name", "instance_type", "image", "subnet_id",
            "security_group_id", "key_name", "associate_public_ip",
            "root_volume_gb", "tags",
        }
        unexpected = set(inputs) - allowed
        if unexpected:
            raise ModuleCatalogError(f"Unsupported AWS Linux VM input: {sorted(unexpected)[0]}.")

        required = allowed - {"associate_public_ip", "root_volume_gb", "tags"}
        missing = sorted(key for key in required if not inputs.get(key))
        if missing:
            raise ModuleCatalogError(f"Missing AWS Linux VM input: {missing[0]}.")

        region = str(inputs["region"]).lower()
        name = str(inputs["name"])
        instance_type = str(inputs["instance_type"])
        image = str(inputs["image"])
        subnet_id = str(inputs["subnet_id"]).lower()
        security_group_id = str(inputs["security_group_id"]).lower()
        key_name = str(inputs["key_name"])
        root_volume_gb = inputs.get("root_volume_gb", 32)
        public_ip = inputs.get("associate_public_ip", False)
        tags = inputs.get("tags", {})

        if not _AWS_REGION.fullmatch(region):
            raise ModuleCatalogError("AWS region is invalid.")
        if not _AWS_NAME.fullmatch(name):
            raise ModuleCatalogError("AWS instance name is invalid.")
        if instance_type not in _AWS_INSTANCE_TYPES:
            raise ModuleCatalogError("AWS instance type is not in the approved catalogue.")
        if image != "ubuntu-24.04":
            raise ModuleCatalogError("AWS image selection is not approved.")
        if not _AWS_RESOURCE_ID.fullmatch(subnet_id) or not subnet_id.startswith("subnet-"):
            raise ModuleCatalogError("AWS subnet ID is invalid.")
        if not _AWS_RESOURCE_ID.fullmatch(security_group_id) or not security_group_id.startswith("sg-"):
            raise ModuleCatalogError("AWS security group ID is invalid.")
        if not _AWS_NAME.fullmatch(key_name):
            raise ModuleCatalogError("AWS SSH key name is invalid.")
        if isinstance(root_volume_gb, bool) or not isinstance(root_volume_gb, int) or not 16 <= root_volume_gb <= 1024:
            raise ModuleCatalogError("AWS root volume must be between 16 and 1024 GiB.")
        if not isinstance(public_ip, bool):
            raise ModuleCatalogError("AWS public IP selection must be boolean.")
        if not isinstance(tags, dict) or len(tags) > 20:
            raise ModuleCatalogError("AWS tags must be an object containing at most 20 entries.")
        normalized_tags: dict[str, str] = {}
        for key, value in tags.items():
            if (
                not isinstance(key, str)
                or not _TAG_KEY.fullmatch(key)
                or key.lower().startswith("aws:")
                or key.lower() in {"managedby", "intelliconopsmodule", "intelliconopsmoduleversion", "name"}
            ):
                raise ModuleCatalogError("AWS tag key is invalid or reserved.")
            if not isinstance(value, str) or len(value) > 256:
                raise ModuleCatalogError("AWS tag value is invalid.")
            normalized_tags[key] = value

        return {
            "region": region,
            "name": name,
            "instance_type": instance_type,
            "image": image,
            "subnet_id": subnet_id,
            "security_group_id": security_group_id,
            "key_name": key_name,
            "associate_public_ip": public_ip,
            "root_volume_gb": root_volume_gb,
            "tags": normalized_tags,
        }

    def _azure_linux_vm(self, inputs: dict[str, Any], subscription_id: str | None) -> dict[str, Any]:
        allowed = {
            "region", "resource_group_name", "name", "size", "image", "subnet_id",
            "ssh_key_reference", "associate_public_ip", "root_volume_gb", "tags",
        }
        unexpected = set(inputs) - allowed
        if unexpected:
            raise ModuleCatalogError(f"Unsupported Azure Linux VM input: {sorted(unexpected)[0]}.")
        required = allowed - {"associate_public_ip", "root_volume_gb", "tags"}
        missing = sorted(key for key in required if not inputs.get(key))
        if missing:
            raise ModuleCatalogError(f"Missing Azure Linux VM input: {missing[0]}.")

        region = str(inputs["region"]).lower()
        resource_group = str(inputs["resource_group_name"])
        name = str(inputs["name"]).lower()
        size = str(inputs["size"])
        image = str(inputs["image"])
        subnet_id = str(inputs["subnet_id"])
        key_reference = str(inputs["ssh_key_reference"])
        public_ip = inputs.get("associate_public_ip", False)
        root_volume_gb = inputs.get("root_volume_gb", 32)
        tags = inputs.get("tags", {})

        if not _AZURE_REGION.fullmatch(region):
            raise ModuleCatalogError("Azure region is invalid.")
        if not _AZURE_RESOURCE_GROUP.fullmatch(resource_group) or resource_group.endswith("."):
            raise ModuleCatalogError("Azure resource group name is invalid.")
        if not _AZURE_NAME.fullmatch(name):
            raise ModuleCatalogError("Azure virtual machine name is invalid.")
        if size not in _AZURE_SIZES:
            raise ModuleCatalogError("Azure virtual machine size is not in the approved catalogue.")
        if image != "ubuntu-24.04":
            raise ModuleCatalogError("Azure image selection is not approved.")
        if not _AZURE_SUBNET_ID.fullmatch(subnet_id):
            raise ModuleCatalogError("Azure subnet resource ID is invalid.")
        subnet_subscription = subnet_id.strip("/").split("/")[1]
        if not subscription_id or subnet_subscription.lower() != subscription_id.lower():
            raise ModuleCatalogError("Azure subnet must belong to the selected subscription.")
        if key_reference != "platform-automation":
            raise ModuleCatalogError("Azure SSH key reference is not approved.")
        if not isinstance(public_ip, bool):
            raise ModuleCatalogError("Azure public IP selection must be boolean.")
        if isinstance(root_volume_gb, bool) or not isinstance(root_volume_gb, int) or not 30 <= root_volume_gb <= 2048:
            raise ModuleCatalogError("Azure OS disk must be between 30 and 2048 GiB.")
        normalized_tags = self._tags(tags, "Azure")

        return {
            "region": region,
            "resource_group_name": resource_group,
            "name": name,
            "size": size,
            "image": image,
            "subnet_id": subnet_id,
            "admin_username": self._automation_username(),
            "admin_ssh_public_key": self._automation_public_key(),
            "associate_public_ip": public_ip,
            "root_volume_gb": root_volume_gb,
            "tags": normalized_tags,
        }

    def _gcp_linux_vm(self, inputs: dict[str, Any], credential_project_id: str | None) -> dict[str, Any]:
        allowed = {
            "project_id", "region", "zone", "name", "machine_type", "image", "subnetwork",
            "service_account_email", "ssh_key_reference", "disk_encryption_key",
            "associate_public_ip", "root_volume_gb", "labels",
        }
        unexpected = set(inputs) - allowed
        if unexpected:
            raise ModuleCatalogError(f"Unsupported GCP Linux VM input: {sorted(unexpected)[0]}.")
        required = allowed - {"associate_public_ip", "root_volume_gb", "labels"}
        missing = sorted(key for key in required if not inputs.get(key))
        if missing:
            raise ModuleCatalogError(f"Missing GCP Linux VM input: {missing[0]}.")

        project_id = str(inputs["project_id"]).lower()
        region = str(inputs["region"]).lower()
        zone = str(inputs["zone"]).lower()
        name = str(inputs["name"]).lower()
        machine_type = str(inputs["machine_type"])
        image = str(inputs["image"])
        subnetwork = str(inputs["subnetwork"])
        service_account_email = str(inputs["service_account_email"]).lower()
        key_reference = str(inputs["ssh_key_reference"])
        disk_encryption_key = str(inputs["disk_encryption_key"])
        public_ip = inputs.get("associate_public_ip", False)
        root_volume_gb = inputs.get("root_volume_gb", 20)
        labels = inputs.get("labels", {})

        if not _GCP_PROJECT.fullmatch(project_id) or project_id != (credential_project_id or "").lower():
            raise ModuleCatalogError("GCP project must match the selected cloud connection.")
        if not _GCP_REGION.fullmatch(region):
            raise ModuleCatalogError("GCP region is invalid.")
        if zone != f"{region}-a" and not re.fullmatch(re.escape(region) + r"-[a-z]", zone):
            raise ModuleCatalogError("GCP zone must belong to the selected region.")
        if not _GCP_NAME.fullmatch(name):
            raise ModuleCatalogError("GCP instance name is invalid.")
        if machine_type not in _GCP_MACHINE_TYPES:
            raise ModuleCatalogError("GCP machine type is not in the approved catalogue.")
        if image != "ubuntu-24.04":
            raise ModuleCatalogError("GCP image selection is not approved.")
        subnet_match = _GCP_SUBNETWORK.fullmatch(subnetwork)
        if not subnet_match or subnet_match.group(1) != project_id or subnet_match.group(2) != region:
            raise ModuleCatalogError("GCP subnetwork must belong to the selected project and region.")
        if not _GCP_SERVICE_ACCOUNT.fullmatch(service_account_email):
            raise ModuleCatalogError("GCP VM service account is invalid.")
        if key_reference != "platform-automation":
            raise ModuleCatalogError("GCP SSH key reference is not approved.")
        if not _GCP_KMS_KEY.fullmatch(disk_encryption_key):
            raise ModuleCatalogError("GCP disk encryption key must be a valid Cloud KMS crypto-key resource name.")
        if not isinstance(public_ip, bool):
            raise ModuleCatalogError("GCP public IP selection must be boolean.")
        if isinstance(root_volume_gb, bool) or not isinstance(root_volume_gb, int) or not 10 <= root_volume_gb <= 2048:
            raise ModuleCatalogError("GCP boot disk must be between 10 and 2048 GiB.")
        if not isinstance(labels, dict) or len(labels) > 20:
            raise ModuleCatalogError("GCP labels must be an object containing at most 20 entries.")
        reserved = {"managed-by", "intelliconops-module", "intelliconops-module-version", "name"}
        normalized_labels: dict[str, str] = {}
        for key, value in labels.items():
            if not isinstance(key, str) or not _GCP_LABEL_KEY.fullmatch(key) or key in reserved:
                raise ModuleCatalogError("GCP label key is invalid or reserved.")
            if not isinstance(value, str) or not _GCP_LABEL_VALUE.fullmatch(value):
                raise ModuleCatalogError("GCP label value is invalid.")
            normalized_labels[key] = value

        return {
            "project_id": project_id,
            "region": region,
            "zone": zone,
            "name": name,
            "machine_type": machine_type,
            "image": image,
            "subnetwork": subnetwork,
            "service_account_email": service_account_email,
            "admin_username": self._automation_username(),
            "admin_ssh_public_key": self._automation_public_key(),
            "disk_encryption_key": disk_encryption_key,
            "associate_public_ip": public_ip,
            "root_volume_gb": root_volume_gb,
            "labels": normalized_labels,
        }

    def _tags(self, tags: Any, provider_label: str) -> dict[str, str]:
        if not isinstance(tags, dict) or len(tags) > 20:
            raise ModuleCatalogError(f"{provider_label} tags must be an object containing at most 20 entries.")
        normalized: dict[str, str] = {}
        reserved = {"managed-by", "intelliconops-module", "intelliconops-module-version", "name"}
        for key, value in tags.items():
            if not isinstance(key, str) or not _TAG_KEY.fullmatch(key) or key.lower() in reserved:
                raise ModuleCatalogError(f"{provider_label} tag key is invalid or reserved.")
            if not isinstance(value, str) or len(value) > 256:
                raise ModuleCatalogError(f"{provider_label} tag value is invalid.")
            normalized[key] = value
        return normalized

    @staticmethod
    def _automation_public_key() -> str:
        private_path = Path(os.getenv("ANSIBLE_PRIVATE_KEY_FILE", "/workspace/ssh/automation_ed25519"))
        public_path = Path(f"{private_path}.pub")
        configured = public_path.read_text(encoding="utf-8").strip() if public_path.is_file() else ""
        if not configured:
            configured = os.getenv("AZURE_ADMIN_SSH_PUBLIC_KEY", "").strip()
        if not _SSH_PUBLIC_KEY.fullmatch(configured):
            raise ModuleCatalogError("The platform automation SSH public key is not configured.")
        return configured

    @staticmethod
    def _automation_username() -> str:
        username = os.getenv("AZURE_ADMIN_USERNAME", "intelliconops").strip()
        if not _LINUX_USERNAME.fullmatch(username):
            raise ModuleCatalogError("The platform automation username is invalid.")
        return username
