import os
import ipaddress
import re
import shlex
from typing import Any

from azure.core.exceptions import ResourceNotFoundError
from azure.identity import ClientSecretCredential
from azure.mgmt.authorization import AuthorizationManagementClient
from azure.mgmt.compute import ComputeManagementClient
from azure.mgmt.network import NetworkManagementClient
from azure.mgmt.resource import ResourceManagementClient

from intelliconops_worker.models import (
    CostExportRequest,
    DiscoveryRequest,
    DriftDetectRequest,
    EstimatePriceRequest,
    JobRequest,
    OrphanCleanupRequest,
    OrphanDetectRequest,
    PreflightRequest,
    RemoteCommandRequest,
    SubnetListRequest,
)
from intelliconops_worker.providers.azure_preflight import (
    actions_allowed,
    capability_map,
    outbound_access_evidence,
    parse_image_urn,
    parse_subnet_id,
    quota_evidence,
)
from intelliconops_worker.ssh_keys import azure_admin_public_key
from intelliconops_worker.providers.azure_skus import available_vm_sizes
from intelliconops_worker.providers.base import CloudProvider
from intelliconops_worker.workflow_resources import ResourceLedger


class AzureProvider(CloudProvider):
    def __init__(self, job: JobRequest | RemoteCommandRequest | PreflightRequest | DiscoveryRequest | DriftDetectRequest | OrphanDetectRequest | OrphanCleanupRequest | SubnetListRequest | EstimatePriceRequest | CostExportRequest | Any):
        # Price estimates use the public Azure Retail Prices API — no
        # authenticated Azure SDK client is needed, so skip credential
        # validation and client construction for EstimatePriceRequest.
        if isinstance(job, EstimatePriceRequest):
            self.subscription_id = job.credentials.subscription_id or ""
            self.compute = None
            self.network = None
            self.resources = None
            self.authorization = None
            self.resource_ledger = ResourceLedger("azure")
            return

        # Cost export needs a real credential for the management API
        # but only minimal SDK clients.
        credentials = job.credentials
        missing = [
            name
            for name, value in {
                "tenant_id": credentials.tenant_id,
                "subscription_id": credentials.subscription_id,
                "client_id": credentials.client_id,
                "client_secret": credentials.client_secret,
            }.items()
            if not value
        ]
        if missing:
            raise ValueError(f"Azure credentials missing: {', '.join(missing)}")

        identity = ClientSecretCredential(
            tenant_id=credentials.tenant_id,
            client_id=credentials.client_id,
            client_secret=credentials.client_secret,
        )
        self._identity = identity
        self.subscription_id = credentials.subscription_id
        self.compute = ComputeManagementClient(identity, self.subscription_id)
        self.network = NetworkManagementClient(identity, self.subscription_id)
        self.resources = ResourceManagementClient(identity, self.subscription_id)
        self.authorization = AuthorizationManagementClient(identity, self.subscription_id)
        self.resource_ledger = ResourceLedger("azure")

    def vm_exists(self, resource_group: str, vm_name: str) -> bool:
        try:
            self.compute.virtual_machines.get(resource_group, vm_name)
            return True
        except ResourceNotFoundError:
            return False

    def vm_sizes(self, location: str, zone: str | None = None) -> list[dict[str, Any]]:
        skus = self.compute.resource_skus.list(filter=f"location eq '{location}'")
        return available_vm_sizes(skus, location, zone)

    def preflight(self, request: PreflightRequest) -> list[dict[str, Any]]:
        checks: list[dict[str, Any]] = []

        def check(key: str, label: str, operation: Any) -> None:
            try:
                status, message, details = operation()
            except Exception as exception:  # Azure failures belong to their individual check.
                azure_error = getattr(exception, "error", None)
                code = getattr(azure_error, "code", None) or type(exception).__name__
                checks.append({
                    "key": key,
                    "label": label,
                    "status": "fail",
                    "message": str(exception),
                    "details": {"code": code},
                })
                return
            checks.append({"key": key, "label": label, "status": status, "message": message, "details": details})

        skus = list(self.compute.resource_skus.list(filter=f"location eq '{request.location}'"))
        matching_sku = next(
            (sku for sku in skus if getattr(sku, "name", "").casefold() == request.size.casefold()),
            None,
        )

        def sku_check() -> tuple[str, str, dict[str, Any]]:
            available = available_vm_sizes(skus, request.location, request.zone)
            option = next((item for item in available if item["name"].casefold() == request.size.casefold()), None)
            if not option:
                return "fail", f"{request.size} is not available at this subscription placement.", {"size": request.size}
            return "pass", f"{request.size} is available in {request.location}.", option

        check("sku", "VM size placement", sku_check)

        def quota_check() -> tuple[str, str, dict[str, Any]]:
            if matching_sku is None:
                return "fail", "Quota cannot be evaluated because the VM size was not found.", {}
            capabilities = capability_map(matching_sku)
            required = int(float(capabilities.get("vCPUs", "0")))
            evidence = quota_evidence(self.compute.usage.list(request.location), matching_sku.family, required)
            if not evidence["passes"]:
                return "fail", f"At least {required} free regional and family vCPUs are required.", evidence
            return "pass", f"Regional and {matching_sku.family} quota can accommodate {required} vCPUs.", evidence

        check("quota", "Compute quota", quota_check)

        def image_check() -> tuple[str, str, dict[str, Any]]:
            publisher, offer, sku, version = parse_image_urn(request.image)
            resolved = version
            if version.casefold() == "latest":
                images = self.compute.virtual_machine_images.list(
                    request.location, publisher, offer, sku, top=1, orderby="name desc"
                )
                if not images:
                    return "fail", "No image versions were found for this image URN.", {"image": request.image}
                resolved = images[0].name
            else:
                self.compute.virtual_machine_images.get(request.location, publisher, offer, sku, version)
            return "pass", f"Image resolves to version {resolved}.", {"image": request.image, "resolved_version": resolved}

        check("image", "Image", image_check)

        subnet_parts: dict[str, str] | None = None
        selected_subnet: Any = None

        def subnet_check() -> tuple[str, str, dict[str, Any]]:
            nonlocal subnet_parts, selected_subnet
            subnet_parts = parse_subnet_id(request.subnet_id)
            if subnet_parts["subscription"].casefold() != self.subscription_id.casefold():
                return "fail", "Subnet belongs to a different Azure subscription.", subnet_parts
            if subnet_parts["subnet"].casefold() == "gatewaysubnet":
                return "fail", "GatewaySubnet is reserved for Azure virtual network gateways and cannot host workload VMs.", subnet_parts
            subnet = self.network.subnets.get(
                subnet_parts["resource_group"], subnet_parts["vnet"], subnet_parts["subnet"]
            )
            selected_subnet = subnet
            vnet = self.network.virtual_networks.get(subnet_parts["resource_group"], subnet_parts["vnet"])
            if str(vnet.location).casefold() != request.location.casefold():
                return "fail", f"Subnet VNet is in {vnet.location}, not {request.location}.", subnet_parts
            state = str(getattr(subnet, "provisioning_state", "") or "unknown")
            if state.casefold() != "succeeded":
                return "fail", f"Subnet provisioning state is {state}.", {**subnet_parts, "provisioning_state": state}
            if request.ingress and not getattr(getattr(subnet, "network_security_group", None), "id", None):
                return "fail", "Managed ingress requires an approved network security group on the workload subnet.", subnet_parts
            return "pass", f"Subnet exists in a {request.location} VNet and is ready.", {**subnet_parts, "provisioning_state": state}

        check("subnet", "Subnet", subnet_check)

        def outbound_check() -> tuple[str, str, dict[str, Any]]:
            if selected_subnet is None:
                raise ValueError("Outbound access cannot be evaluated because the subnet was not resolved.")
            return outbound_access_evidence(selected_subnet, request.public_ip)

        check("outbound", "Outbound connectivity", outbound_check)

        def providers_check() -> tuple[str, str, dict[str, Any]]:
            namespaces = ["Microsoft.Compute", "Microsoft.Network", "Microsoft.Resources"]
            states = {name: str(self.resources.providers.get(name).registration_state) for name in namespaces}
            unavailable = [name for name, state in states.items() if state.casefold() != "registered"]
            if unavailable:
                return "fail", f"Required resource providers are not registered: {', '.join(unavailable)}.", {"providers": states}
            return "pass", "Required Azure resource providers are registered.", {"providers": states}

        check("providers", "Resource providers", providers_check)

        def permissions_check() -> tuple[str, str, dict[str, Any]]:
            target_required = [
                "Microsoft.Compute/virtualMachines/read",
                "Microsoft.Compute/virtualMachines/write",
                "Microsoft.Compute/disks/write",
                "Microsoft.Network/networkInterfaces/read",
                "Microsoft.Network/networkInterfaces/write",
            ]
            if request.public_ip:
                target_required.extend([
                    "Microsoft.Network/publicIPAddresses/read",
                    "Microsoft.Network/publicIPAddresses/write",
                ])
            parsed_subnet = subnet_parts or parse_subnet_id(request.subnet_id)
            subnet_required = [
                "Microsoft.Network/virtualNetworks/subnets/read",
                "Microsoft.Network/virtualNetworks/subnets/join/action",
            ]
            if request.ingress:
                subnet_required.extend([
                    "Microsoft.Network/networkSecurityGroups/securityRules/read",
                    "Microsoft.Network/networkSecurityGroups/securityRules/write",
                    "Microsoft.Network/networkSecurityGroups/securityRules/delete",
                ])
            try:
                subnet_permissions = self.authorization.permissions.list_for_resource(
                    parsed_subnet["resource_group"],
                    "Microsoft.Network",
                    f"virtualNetworks/{parsed_subnet['vnet']}",
                    "subnets",
                    parsed_subnet["subnet"],
                )
                subnet_allowed, subnet_missing = actions_allowed(subnet_permissions, subnet_required)
                if not subnet_allowed:
                    return (
                        "fail",
                        "The service principal cannot use the selected subnet.",
                        {"missing_actions": subnet_missing, "scope": request.subnet_id},
                    )
                exists = self.resources.resource_groups.check_existence(request.resource_group)
                if not exists:
                    return (
                        "warning",
                        "Subnet access is valid. The target resource group does not exist yet — it will be created automatically when the first VM is provisioned. Write permissions cannot be fully enumerated until then.",
                        {"resource_group": request.resource_group, "required_actions": target_required},
                    )
                permissions = self.authorization.permissions.list_for_resource_group(request.resource_group)
                allowed, missing = actions_allowed(permissions, target_required)
                if not allowed:
                    return "fail", "The service principal is missing required build permissions.", {"missing_actions": missing}
                return (
                    "pass",
                    "The service principal has the required compute, network and subnet permissions.",
                    {"target_actions": target_required, "subnet_actions": subnet_required},
                )
            except Exception as exception:
                return (
                    "warning",
                    f"Effective permissions could not be enumerated: {exception}",
                    {"resource_group": request.resource_group, "required_actions": target_required + subnet_required},
                )

        check("permissions", "Effective permissions", permissions_check)
        return checks

    def discover(self) -> dict[str, Any]:
        """Discover existing Azure resources across all resource groups.

        Returns a dictionary with resource_groups_scanned, total_discovered,
        and a list of discovered VMs with their associated resources.
        """
        discovered: list[dict[str, Any]] = []
        resource_groups: list[str] = []

        try:
            for rg in self.resources.resource_groups.list():
                resource_groups.append(rg.name)
                try:
                    vms = self.compute.virtual_machines.list(rg.name)
                    for vm in vms:
                        instance_view = getattr(vm, "instance_view", None)
                        if instance_view is None:
                            try:
                                instance_view = self.compute.virtual_machines.instance_view(rg.name, vm.name)
                            except Exception:
                                instance_view = None
                        power = next(
                            (
                                s.code.split("/", 1)[1]
                                for s in (getattr(instance_view, "statuses", None) or [])
                                if getattr(s, "code", "").startswith("PowerState/")
                            ),
                            None,
                        )
                        status = {"running": "running", "deallocated": "stopped", "stopped": "stopped"}.get(
                            power, power or "Unknown"
                        )

                        vm_dict: dict[str, Any] = {
                            "resource_type": "virtual_machine",
                            "external_id": vm.id,
                            "name": vm.name,
                            "resource_group": rg.name,
                            "region": vm.location,
                            "status": status,
                            "size": getattr(vm, "hardware_profile", None) and getattr(vm.hardware_profile, "vm_size", None),
                            "image": None,
                            "os_disk_gb": None,
                            "private_ip": None,
                            "public_ip": None,
                            "tags": getattr(vm, "tags", None) or {},
                            "raw": None,
                        }

                        # Extract OS disk size if available
                        if hasattr(vm, "storage_profile") and vm.storage_profile:
                            os_disk = getattr(vm.storage_profile, "os_disk", None)
                            if os_disk and hasattr(os_disk, "disk_size_gb"):
                                vm_dict["os_disk_gb"] = os_disk.disk_size_gb
                            if os_disk and hasattr(os_disk, "image") and os_disk.image:
                                ref = getattr(os_disk.image, "id", None)
                                vm_dict["image"] = ref

                        # Extract network info
                        if hasattr(vm, "network_profile") and vm.network_profile:
                            for nic_ref in getattr(vm.network_profile, "network_interfaces", []) or []:
                                nic_parts = (nic_ref.id or "").split("/")
                                if len(nic_parts) >= 9:
                                    try:
                                        nic = self.network.network_interfaces.get(
                                            nic_parts[4], nic_parts[8]  # resource group, nic name
                                        )
                                        for ip_cfg in getattr(nic, "ip_configurations", []) or []:
                                            priv = getattr(ip_cfg, "private_ip_address", None)
                                            if priv and vm_dict["private_ip"] is None:
                                                vm_dict["private_ip"] = priv
                                            pip_ref = getattr(ip_cfg, "public_ip_address", None)
                                            if pip_ref and pip_ref.id:
                                                pip_parts = pip_ref.id.split("/")
                                                if len(pip_parts) >= 9:
                                                    try:
                                                        pip = self.network.public_ip_addresses.get(
                                                            pip_parts[4], pip_parts[8]
                                                        )
                                                        vm_dict["public_ip"] = getattr(pip, "ip_address", None)
                                                    except Exception:
                                                        pass
                                    except Exception:
                                        pass
                        discovered.append(vm_dict)
                except Exception:
                    # Individual resource group failures should not stop discovery
                    pass

        except Exception as exc:
            return {
                "ok": False,
                "resources": [],
                "resource_groups_scanned": len(resource_groups),
                "total_discovered": 0,
                "error": str(exc),
            }

        return {
            "ok": True,
            "resources": discovered,
            "resource_groups_scanned": len(resource_groups),
            "total_discovered": len(discovered),
        }

    def run_command(self, resource_group: str, vm_name: str, command: str) -> str:
        bounded_command = f"timeout 45s bash -lc {shlex.quote(command)}"
        result = self.compute.virtual_machines.begin_run_command(
            resource_group,
            vm_name,
            {"command_id": "RunShellScript", "script": [bounded_command]},
        ).result()

        output = "\n".join(item.message or "" for item in (result.value or [])).strip()
        return output[-65536:] if output else "Command completed without output."

    def ssh_host_public_key(self, resource_group: str, vm_name: str) -> str:
        result = self.compute.virtual_machines.begin_run_command(
            resource_group,
            vm_name,
            {
                "command_id": "RunShellScript",
                "script": ["test -r /etc/ssh/ssh_host_ed25519_key.pub && cat /etc/ssh/ssh_host_ed25519_key.pub"],
            },
        ).result()
        output = "\n".join(item.message or "" for item in (result.value or []))
        match = re.search(r"\b(ssh-ed25519\s+[A-Za-z0-9+/]+={0,3})(?:\s|$)", output)
        if not match:
            raise ValueError("Azure Run Command did not return the VM's Ed25519 SSH host key.")

        return match.group(1)

    def execute(self, job: JobRequest) -> dict[str, Any]:
        if job.action == "create":
            return self._create(job)
        if job.action == "compensate":
            return self._compensate(job)
        if job.action == "start":
            self.compute.virtual_machines.begin_start(job.vm.resource_group, job.vm.name).result()
        elif job.action == "stop":
            self.compute.virtual_machines.begin_deallocate(job.vm.resource_group, job.vm.name).result()
        elif job.action == "restart":
            self.compute.virtual_machines.begin_restart(job.vm.resource_group, job.vm.name).result()
        elif job.action == "delete":
            self._delete_managed_ingress(job)
            self.compute.virtual_machines.begin_delete(job.vm.resource_group, job.vm.name).result()
            return {"external_id": job.vm.external_id, "status": "deleted", "provider": "azure"}

        return self._state(job)

    def _create(self, job: JobRequest) -> dict[str, Any]:
        network = job.vm.network or {}
        subnet_id = network.get("subnet_id")
        ssh_key = azure_admin_public_key()
        if not subnet_id:
            raise ValueError("Azure builds require a subnet resource ID.")

        resource_group_id = f"/subscriptions/{self.subscription_id}/resourceGroups/{job.vm.resource_group}"
        resource_group_existed = self.resources.resource_groups.check_existence(job.vm.resource_group)
        self.resource_ledger.record(
            "resource_group", job.vm.resource_group, resource_group_id, "placement", "creating",
            not resource_group_existed,
        )
        resource_group = self.resources.resource_groups.create_or_update(
            job.vm.resource_group, {"location": job.vm.region}
        )
        self.resource_ledger.record(
            "resource_group", job.vm.resource_group, resource_group.id or resource_group_id, "placement",
            "reused" if resource_group_existed else "created", not resource_group_existed,
        )
        public_ip = None
        public_ip_id = None
        if network.get("public_ip"):
            public_ip_name = f"{job.vm.name}-pip"
            public_ip_id = self._resource_id(
                job.vm.resource_group, "Microsoft.Network", "publicIPAddresses", public_ip_name
            )
            public_ip_existed = self._exists(
                lambda: self.network.public_ip_addresses.get(job.vm.resource_group, public_ip_name)
            )
            self.resource_ledger.record(
                "public_ip", public_ip_name, public_ip_id, "network", "creating", not public_ip_existed,
            )
            public_ip = self.network.public_ip_addresses.begin_create_or_update(
                job.vm.resource_group,
                public_ip_name,
                {
                    "location": job.vm.region,
                    "sku": {"name": "Standard"},
                    "public_ip_allocation_method": "Static",
                },
            ).result()
            public_ip_id = public_ip.id
            self.resource_ledger.record(
                "public_ip", public_ip_name, public_ip_id, "network",
                "reused" if public_ip_existed else "created", not public_ip_existed,
                {"ip_address": public_ip.ip_address},
            )

        ip_configuration: dict[str, Any] = {"name": "primary", "subnet": {"id": subnet_id}}
        if public_ip_id:
            ip_configuration["public_ip_address"] = {"id": public_ip_id}
        nic_name = f"{job.vm.name}-nic"
        nic_id = self._resource_id(job.vm.resource_group, "Microsoft.Network", "networkInterfaces", nic_name)
        nic_existed = self._exists(lambda: self.network.network_interfaces.get(job.vm.resource_group, nic_name))
        self.resource_ledger.record(
            "network_interface", nic_name, nic_id, "network", "creating", not nic_existed,
        )
        nic = self.network.network_interfaces.begin_create_or_update(
            job.vm.resource_group,
            nic_name,
            {"location": job.vm.region, "ip_configurations": [ip_configuration]},
        ).result()
        self.resource_ledger.record(
            "network_interface", nic_name, nic.id or nic_id, "network",
            "reused" if nic_existed else "created", not nic_existed,
        )
        self._apply_managed_ingress(job, nic, parse_subnet_id(subnet_id))

        publisher, offer, sku, version = job.vm.image.split(":", 3)
        vm_id = self._resource_id(job.vm.resource_group, "Microsoft.Compute", "virtualMachines", job.vm.name)
        vm_existed = self._exists(lambda: self.compute.virtual_machines.get(job.vm.resource_group, job.vm.name))
        self.resource_ledger.record(
            "virtual_machine", job.vm.name, vm_id, "compute", "creating", not vm_existed,
        )
        vm = self.compute.virtual_machines.begin_create_or_update(
            job.vm.resource_group,
            job.vm.name,
            {
                "location": job.vm.region,
                "hardware_profile": {"vm_size": job.vm.size},
                "storage_profile": {
                    "image_reference": {
                        "publisher": publisher,
                        "offer": offer,
                        "sku": sku,
                        "version": version,
                    },
                    "os_disk": {
                        "create_option": "FromImage",
                        "disk_size_gb": job.vm.os_disk_gb,
                        "managed_disk": {"storage_account_type": "StandardSSD_LRS"},
                    },
                },
                "os_profile": {
                    "computer_name": job.vm.name,
                    "admin_username": os.getenv("AZURE_ADMIN_USERNAME", "intelliconops"),
                    "linux_configuration": {
                        "disable_password_authentication": True,
                        "ssh": {
                            "public_keys": [{
                                "path": f"/home/{os.getenv('AZURE_ADMIN_USERNAME', 'intelliconops')}/.ssh/authorized_keys",
                                "key_data": ssh_key,
                            }]
                        },
                    },
                },
                "network_profile": {"network_interfaces": [{"id": nic.id, "primary": True}]},
                "tags": {"managed-by": "intelliconops", "intelliconops-job-id": str(job.job_id)},
            },
        ).result()
        self.resource_ledger.record(
            "virtual_machine", job.vm.name, vm.id or vm_id, "compute",
            "reused" if vm_existed else "created", not vm_existed,
        )
        os_disk = getattr(getattr(vm, "storage_profile", None), "os_disk", None)
        managed_disk_id = getattr(getattr(os_disk, "managed_disk", None), "id", None)
        if managed_disk_id:
            self.resource_ledger.record(
                "managed_disk", getattr(os_disk, "name", None) or f"{job.vm.name}-osdisk",
                managed_disk_id, "storage", "created" if not vm_existed else "reused", not vm_existed,
            )

        nic = self.network.network_interfaces.get(job.vm.resource_group, nic_name)
        return {
            "external_id": vm.id,
            "status": "running",
            "private_ip": nic.ip_configurations[0].private_ip_address,
            "public_ip": public_ip.ip_address if public_ip else None,
            "provider": "azure",
        }

    def _apply_managed_ingress(self, job: JobRequest, nic: Any, subnet_parts: dict[str, str]) -> None:
        ingress = self._validated_managed_ingress(job.vm.network or {})
        if not ingress:
            return
        if not (job.vm.network or {}).get("public_ip") and any(
            rule.get("source") != "VirtualNetwork" for rule in ingress
        ):
            raise ValueError("Managed external ingress requires a public IP.")

        subnet = self.network.subnets.get(
            subnet_parts["resource_group"], subnet_parts["vnet"], subnet_parts["subnet"]
        )
        nsg_ref = getattr(subnet, "network_security_group", None)
        nsg_id = getattr(nsg_ref, "id", None)
        if not nsg_id:
            raise ValueError(
                "Managed ingress requires the selected subnet to have a network security group. "
                "Provision connectivity first or attach an approved NSG to the workload subnet."
            )
        nsg_parts = nsg_id.strip("/").split("/")
        try:
            nsg_resource_group = nsg_parts[nsg_parts.index("resourceGroups") + 1]
            nsg_name = nsg_parts[nsg_parts.index("networkSecurityGroups") + 1]
        except (ValueError, IndexError) as exception:
            raise ValueError("The workload subnet returned an invalid network security group resource ID.") from exception

        private_ip = nic.ip_configurations[0].private_ip_address
        existing_rules = list(self.network.security_rules.list(nsg_resource_group, nsg_name))
        used_priorities = {int(rule.priority) for rule in existing_rules if getattr(rule, "priority", None)}
        existing_by_name = {str(rule.name).casefold(): rule for rule in existing_rules}
        for ingress_rule in ingress:
            rule_name = self._managed_ingress_rule_name(job.vm.name, str(ingress_rule["name"]))
            existing = existing_by_name.get(rule_name.casefold())
            priority = int(existing.priority) if existing and getattr(existing, "priority", None) else self._next_nsg_priority(used_priorities)
            used_priorities.add(priority)
            rule_id = f"{nsg_id}/securityRules/{rule_name}"
            self.resource_ledger.record(
                "network_security_rule", rule_name, rule_id, "network", "creating", existing is None,
                {"nsg_resource_group": nsg_resource_group, "nsg_name": nsg_name},
            )
            self.network.security_rules.begin_create_or_update(
                nsg_resource_group,
                nsg_name,
                rule_name,
                {
                    "protocol": "Tcp",
                    "source_port_range": "*",
                    "destination_port_range": str(ingress_rule["port"]),
                    "source_address_prefix": ingress_rule["source"],
                    "destination_address_prefix": f"{private_ip}/32",
                    "access": "Allow",
                    "priority": priority,
                    "direction": "Inbound",
                    "description": f"IntelliconOps managed ingress for {job.vm.name}",
                },
            ).result()
            self.resource_ledger.record(
                "network_security_rule", rule_name, rule_id, "network",
                "reused" if existing else "created", existing is None,
                {"nsg_resource_group": nsg_resource_group, "nsg_name": nsg_name, "priority": priority},
            )

    def _delete_managed_ingress(self, job: JobRequest) -> None:
        ingress = self._validated_managed_ingress(job.vm.network or {})
        subnet_id = (job.vm.network or {}).get("subnet_id")
        if not ingress or not subnet_id:
            return
        subnet_parts = parse_subnet_id(subnet_id)
        subnet = self.network.subnets.get(
            subnet_parts["resource_group"], subnet_parts["vnet"], subnet_parts["subnet"]
        )
        nsg_id = getattr(getattr(subnet, "network_security_group", None), "id", None)
        if not nsg_id:
            return
        parts = nsg_id.strip("/").split("/")
        nsg_resource_group = parts[parts.index("resourceGroups") + 1]
        nsg_name = parts[parts.index("networkSecurityGroups") + 1]
        for ingress_rule in ingress:
            rule_name = self._managed_ingress_rule_name(job.vm.name, str(ingress_rule["name"]))
            try:
                self.network.security_rules.begin_delete(nsg_resource_group, nsg_name, rule_name).result()
            except ResourceNotFoundError:
                pass

    @staticmethod
    def _managed_ingress_rule_name(vm_name: str, ingress_name: str) -> str:
        safe_vm = re.sub(r"[^a-zA-Z0-9_-]", "-", vm_name)[:40]
        safe_rule = re.sub(r"[^a-zA-Z0-9_-]", "-", ingress_name)[:24]
        return f"iops-{safe_vm}-{safe_rule}"

    @staticmethod
    def _validated_managed_ingress(network: dict[str, Any]) -> list[dict[str, Any]]:
        ingress = network.get("ingress") or []
        if not isinstance(ingress, list) or len(ingress) > 10:
            raise ValueError("Managed ingress must be an array containing at most 10 rules.")
        validated: list[dict[str, Any]] = []
        names: set[str] = set()
        for rule in ingress:
            if not isinstance(rule, dict):
                raise ValueError("Every managed ingress rule must be an object.")
            name = rule.get("name")
            protocol = str(rule.get("protocol", "tcp")).lower()
            port = rule.get("port")
            source = rule.get("source")
            if not isinstance(name, str) or not re.fullmatch(r"[a-z][a-z0-9_]{1,31}", name) or name in names:
                raise ValueError("Managed ingress names must be unique lowercase snake_case values.")
            if protocol != "tcp" or not isinstance(port, int) or isinstance(port, bool) or not 1 <= port <= 65535:
                raise ValueError("Managed ingress supports TCP ports from 1 to 65535.")
            if source not in {"Internet", "VirtualNetwork"}:
                try:
                    if not isinstance(source, str) or ipaddress.ip_network(source, strict=False).version != 4:
                        raise ValueError
                except ValueError as exception:
                    raise ValueError("Managed ingress source must be Internet, VirtualNetwork, or an IPv4 CIDR.") from exception
            validated.append({"name": name, "protocol": protocol, "port": port, "source": source})
            names.add(name)
        return validated

    @staticmethod
    def _next_nsg_priority(used: set[int]) -> int:
        for priority in range(200, 4097):
            if priority not in used:
                return priority
        raise ValueError("The subnet network security group has no available managed-rule priority.")

    def _resource_id(self, resource_group: str, namespace: str, resource_type: str, name: str) -> str:
        return (
            f"/subscriptions/{self.subscription_id}/resourceGroups/{resource_group}/"
            f"providers/{namespace}/{resource_type}/{name}"
        )

    @staticmethod
    def _exists(operation: Any) -> bool:
        try:
            operation()
            return True
        except ResourceNotFoundError:
            return False

    def _compensate(self, job: JobRequest) -> dict[str, Any]:
        """Delete provider resources created by a failed create workflow.

        Resources are deleted in reverse dependency order (VM, NIC, then PIP).
        Resource groups are intentionally not deleted to avoid removing
        unrelated resources that may share the group.
        """
        resources = job.compensate_resources or []
        if not resources:
            raise ValueError("Compensation requires a non-empty resource list.")

        owned = [r for r in resources if r.get("created_by_job")]
        if not owned:
            return {"status": "no_compensation_needed", "provider": "azure", "message": "No resources were created by this job."}

        cleanup_order = ["network_security_rule", "virtual_machine", "network_interface", "public_ip"]
        deleted: list[str] = []
        skipped: list[str] = []
        failed_cleanup: list[dict[str, Any]] = []

        for resource_type in cleanup_order:
            matches = [r for r in owned if r.get("resource_type") == resource_type and r.get("resource_id")]
            for resource in matches:
                name = resource.get("name", "unknown")
                resource_id = resource.get("resource_id", "")
                self.resource_ledger.record(
                    resource_type, name, resource_id,
                    resource.get("phase", "unknown"), "deleting", True,
                )
                try:
                    if resource_type == "network_security_rule":
                        metadata = resource.get("metadata") or {}
                        poller = self.network.security_rules.begin_delete(
                            metadata.get("nsg_resource_group", job.vm.resource_group),
                            metadata.get("nsg_name", ""),
                            name,
                        )
                    elif resource_type == "virtual_machine":
                        poller = self.compute.virtual_machines.begin_delete(
                            job.vm.resource_group, name
                        )
                    elif resource_type == "network_interface":
                        poller = self.network.network_interfaces.begin_delete(
                            job.vm.resource_group, name
                        )
                    elif resource_type == "public_ip":
                        poller = self.network.public_ip_addresses.begin_delete(
                            job.vm.resource_group, name
                        )
                    else:
                        skipped.append(f"{resource_type}:{name} (unsupported type)")
                        self.resource_ledger.record(
                            resource_type, name, resource_id,
                            resource.get("phase", "unknown"), "skipped", True,
                        )
                        continue

                    poller.result()
                    deleted.append(f"{resource_type}:{name}")
                    self.resource_ledger.record(
                        resource_type, name, resource_id,
                        resource.get("phase", "unknown"), "deleted", True,
                    )

                except ResourceNotFoundError:
                    deleted.append(f"{resource_type}:{name} (already absent)")
                    self.resource_ledger.record(
                        resource_type, name, resource_id,
                        resource.get("phase", "unknown"), "deleted", True,
                    )
                except Exception as exc:
                    failed_cleanup.append({
                        "resource_type": resource_type,
                        "name": name,
                        "resource_id": resource_id,
                        "error": str(exc)[:2000],
                    })
                    self.resource_ledger.record(
                        resource_type, name, resource_id,
                        resource.get("phase", "unknown"), "cleanup_failed", True,
                        {"error": str(exc)[:1000]},
                    )

        outcome: dict[str, Any] = {
            "status": "compensated",
            "provider": "azure",
            "deleted": deleted,
            "skipped": skipped,
        }
        if failed_cleanup:
            outcome["failed_cleanup"] = failed_cleanup
            outcome["status"] = "compensated_with_errors"

        return outcome

    def detect_drift(self, request: "DriftDetectRequest") -> dict[str, Any]:
        """Fetch the current provider state for a VM and compare against desired state.

        Returns the observed state from Azure and a list of drifted fields.
        """
        try:
            vm = self.compute.virtual_machines.get(request.resource_group, request.vm_name)
        except ResourceNotFoundError:
            return {
                "ok": False,
                "external_id": request.external_id,
                "vm_name": request.vm_name,
                "drift_status": "unknown",
                "observed_state": {},
                "drifted_fields": [],
                "error": f"VM '{request.vm_name}' was not found in resource group '{request.resource_group}'. It may have been deleted outside IntelliconOps.",
            }
        except Exception as exc:
            return {
                "ok": False,
                "external_id": request.external_id,
                "vm_name": request.vm_name,
                "drift_status": "unknown",
                "observed_state": {},
                "drifted_fields": [],
                "error": f"Failed to fetch VM state: {exc}",
            }

        # A name may have been reused or a request may reference the wrong
        # subscription. Bind the observation to the actual provider identity.
        actual_id = getattr(vm, "id", None)
        if not isinstance(actual_id, str) or actual_id.casefold() != request.external_id.casefold():
            return {
                "ok": False,
                "external_id": request.external_id,
                "vm_name": request.vm_name,
                "drift_status": "unknown",
                "observed_state": {},
                "drifted_fields": [],
                "error": "The observed resource does not match the requested VM identity.",
            }

        # Build observed state from the live Azure VM
        observed: dict[str, Any] = {
            "name": vm.name,
            "region": vm.location,
            "size": getattr(getattr(vm, "hardware_profile", None), "vm_size", None),
            "resource_group": request.resource_group,
        }

        # Extract image reference
        storage = getattr(vm, "storage_profile", None)
        if storage and hasattr(storage, "image_reference") and storage.image_reference:
            img = storage.image_reference
            observed["image"] = f"{img.publisher}:{img.offer}:{img.sku}:{img.version}"

        # Extract OS disk size
        os_disk = getattr(storage, "os_disk", None) if storage else None
        if os_disk and hasattr(os_disk, "disk_size_gb"):
            observed["os_disk_gb"] = os_disk.disk_size_gb

        # Extract network info (private/public IP)
        network_profile = getattr(vm, "network_profile", None)
        if network_profile:
            for nic_ref in getattr(network_profile, "network_interfaces", []) or []:
                nic_parts = (nic_ref.id or "").split("/")
                if len(nic_parts) >= 9:
                    try:
                        nic = self.network.network_interfaces.get(nic_parts[4], nic_parts[8])
                        for ip_cfg in getattr(nic, "ip_configurations", []) or []:
                            priv = getattr(ip_cfg, "private_ip_address", None)
                            if priv and "private_ip" not in observed:
                                observed["private_ip"] = priv
                            pip_ref = getattr(ip_cfg, "public_ip_address", None)
                            if pip_ref and pip_ref.id:
                                pip_parts = pip_ref.id.split("/")
                                if len(pip_parts) >= 9 and "public_ip" not in observed:
                                    try:
                                        pip = self.network.public_ip_addresses.get(pip_parts[4], pip_parts[8])
                                        observed["public_ip"] = getattr(pip, "ip_address", None)
                                    except Exception:
                                        pass
                    except Exception:
                        pass

        # Get power state from instance view
        try:
            instance_view = self.compute.virtual_machines.instance_view(request.resource_group, request.vm_name)
            power = next(
                (s.code.split("/", 1)[1] for s in instance_view.statuses if s.code.startswith("PowerState/")),
                "unknown",
            )
            observed["status"] = {"running": "running", "deallocated": "stopped", "stopped": "stopped"}.get(
                power, power
            )
        except Exception:
            observed["status"] = "unknown"

        # Compare against desired state if provided
        desired = request.desired_state or {}
        drift_fields = self._compare_states(desired, observed)

        drift_status = "drifted" if any(f["drifted"] for f in drift_fields) else "in_sync"

        return {
            "ok": True,
            "external_id": actual_id,
            "identity_verified": True,
            "vm_name": request.vm_name,
            "drift_status": drift_status,
            "observed_state": observed,
            "drifted_fields": drift_fields,
            "error": None,
        }

    @staticmethod
    def _compare_states(
        desired: dict[str, Any], observed: dict[str, Any]
    ) -> list[dict[str, Any]]:
        """Compare desired vs observed state and return drifted fields."""
        comparable_fields = [
            ("size", "VM Size"),
            ("image", "Image"),
            ("os_disk_gb", "OS Disk (GB)"),
            ("status", "Power State"),
            ("private_ip", "Private IP"),
            ("public_ip", "Public IP"),
        ]

        drifted: list[dict[str, Any]] = []
        for field, label in comparable_fields:
            d = desired.get(field)
            o = observed.get(field)
            if d is not None and d != o:
                drifted.append({
                    "field": field,
                    "label": label,
                    "desired": d,
                    "observed": o,
                    "drifted": True,
                })
            else:
                drifted.append({
                    "field": field,
                    "label": label,
                    "desired": d,
                    "observed": o,
                    "drifted": False,
                })

        return drifted

    def detect_orphans(self) -> dict[str, Any]:
        """Discover orphaned Azure resources: unattached managed disks, NICs,
        and public IP addresses that are no longer associated with any VM.

        An orphan is a billable resource that serves no purpose and should be
        reviewed for cleanup.
        """
        # --- 1. Collect all VM-attached resource IDs ---
        attached_disks: set[str] = set()
        attached_nics: set[str] = set()
        attached_pips: set[str] = set()
        resource_groups: set[str] = set()

        for rg in self.resources.resource_groups.list():
            resource_groups.add(rg.name)
            try:
                for vm in self.compute.virtual_machines.list(rg.name):
                    # OS disk
                    storage = getattr(vm, "storage_profile", None)
                    if storage:
                        os_disk = getattr(storage, "os_disk", None)
                        if os_disk:
                            managed = getattr(os_disk, "managed_disk", None)
                            if managed and managed.id:
                                attached_disks.add(managed.id.casefold())
                        for data_disk in getattr(storage, "data_disks", []) or []:
                            managed = getattr(data_disk, "managed_disk", None)
                            if managed and managed.id:
                                attached_disks.add(managed.id.casefold())

                    # NICs
                    network = getattr(vm, "network_profile", None)
                    if network:
                        for nic_ref in getattr(network, "network_interfaces", []) or []:
                            if nic_ref.id:
                                attached_nics.add(nic_ref.id.casefold())
            except Exception:
                pass

        # --- 2. Find orphaned managed disks ---
        orphaned: list[dict[str, Any]] = []
        disk_pricing = {  # Est. USD/GB/month for common types
            "Standard_LRS": 0.05, "StandardSSD_LRS": 0.075,
            "Premium_LRS": 0.15, "UltraSSD_LRS": 0.12,
        }

        for rg_name in resource_groups:
            try:
                for disk in self.compute.disks.list_by_resource_group(rg_name):
                    if (disk.id or "").casefold() in attached_disks:
                        continue
                    if getattr(disk, "managed_by", None):
                        continue

                    sku_name = getattr(getattr(disk, "sku", None), "name", None) or "Standard_LRS"
                    size_gb = getattr(disk, "disk_size_gb", None) or 0
                    orphaned.append({
                        "resource_type": "managed_disk",
                        "name": disk.name,
                        "resource_id": disk.id,
                        "resource_group": rg_name,
                        "region": disk.location,
                        "status": getattr(disk, "provisioning_state", None),
                        "size_gb": size_gb,
                        "sku": sku_name,
                        "ip_address": None,
                        "created_in_provider_at": disk.time_created.isoformat() if getattr(disk, "time_created", None) else None,
                        "monthly_cost_estimate": round(size_gb * disk_pricing.get(sku_name, 0.05), 4),
                        "raw": None,
                    })
            except Exception:
                pass

        # --- 3. Find orphaned NICs ---
        for rg_name in resource_groups:
            try:
                for nic in self.network.network_interfaces.list(rg_name):
                    if (nic.id or "").casefold() in attached_nics:
                        continue
                    # A NIC with no VM reference is orphaned
                    vm_ref = getattr(nic, "virtual_machine", None)
                    if vm_ref and vm_ref.id:
                        continue

                    orphaned.append({
                        "resource_type": "network_interface",
                        "name": nic.name,
                        "resource_id": nic.id,
                        "resource_group": rg_name,
                        "region": nic.location,
                        "status": getattr(nic, "provisioning_state", None),
                        "size_gb": None,
                        "sku": None,
                        "ip_address": None,
                        "created_in_provider_at": None,
                        "monthly_cost_estimate": 0.0,  # NICs are free
                        "raw": None,
                    })
            except Exception:
                pass

        # --- 4. Find orphaned public IPs (not attached to any NIC) ---
        for rg_name in resource_groups:
            try:
                for pip in self.network.public_ip_addresses.list(rg_name):
                    ip_config = getattr(pip, "ip_configuration", None)
                    if ip_config and ip_config.id:
                        continue  # attached to a NIC
                    orphaned.append({
                        "resource_type": "public_ip_address",
                        "name": pip.name,
                        "resource_id": pip.id,
                        "resource_group": rg_name,
                        "region": pip.location,
                        "status": getattr(pip, "provisioning_state", None),
                        "size_gb": None,
                        "sku": getattr(getattr(pip, "sku", None), "name", None),
                        "ip_address": getattr(pip, "ip_address", None),
                        "created_in_provider_at": None,
                        "monthly_cost_estimate": 3.60,  # ~$3.60/mo for a static Standard
                        "raw": None,
                    })
            except Exception:
                pass

        return {
            "ok": True,
            "resources": orphaned,
            "resource_groups_scanned": len(resource_groups),
            "total_orphaned": len(orphaned),
            "error": None,
        }

    def cleanup_orphan(self, request: "OrphanCleanupRequest") -> dict[str, Any]:
        """Delete a single orphaned Azure resource with confirmation.

        Only deletes resources that are confirmed unattached.
        """
        try:
            if request.resource_type == "managed_disk":
                # Double-check: is the disk still unattached?
                try:
                    disk = self.compute.disks.get(request.resource_group, request.name)
                    if getattr(disk, "managed_by", None):
                        return {
                            "ok": False,
                            "resource_type": request.resource_type,
                            "name": request.name,
                            "resource_id": request.resource_id,
                            "deleted": False,
                            "error": "Disk is now attached to a VM. Cleanup aborted.",
                        }
                except ResourceNotFoundError:
                    return {
                        "ok": True,
                        "resource_type": request.resource_type,
                        "name": request.name,
                        "resource_id": request.resource_id,
                        "deleted": True,
                        "error": None,
                    }
                self.compute.disks.begin_delete(request.resource_group, request.name).result()

            elif request.resource_type == "network_interface":
                try:
                    nic = self.network.network_interfaces.get(request.resource_group, request.name)
                    if getattr(nic, "virtual_machine", None):
                        return {
                            "ok": False,
                            "resource_type": request.resource_type,
                            "name": request.name,
                            "resource_id": request.resource_id,
                            "deleted": False,
                            "error": "NIC is now attached to a VM. Cleanup aborted.",
                        }
                except ResourceNotFoundError:
                    return {
                        "ok": True,
                        "resource_type": request.resource_type,
                        "name": request.name,
                        "resource_id": request.resource_id,
                        "deleted": True,
                        "error": None,
                    }
                self.network.network_interfaces.begin_delete(request.resource_group, request.name).result()

            elif request.resource_type == "public_ip_address":
                try:
                    pip = self.network.public_ip_addresses.get(request.resource_group, request.name)
                    if getattr(pip, "ip_configuration", None):
                        return {
                            "ok": False,
                            "resource_type": request.resource_type,
                            "name": request.name,
                            "resource_id": request.resource_id,
                            "deleted": False,
                            "error": "Public IP is now attached to a NIC. Cleanup aborted.",
                        }
                except ResourceNotFoundError:
                    return {
                        "ok": True,
                        "resource_type": request.resource_type,
                        "name": request.name,
                        "resource_id": request.resource_id,
                        "deleted": True,
                        "error": None,
                    }
                self.network.public_ip_addresses.begin_delete(request.resource_group, request.name).result()

            else:
                return {
                    "ok": False,
                    "resource_type": request.resource_type,
                    "name": request.name,
                    "resource_id": request.resource_id,
                    "deleted": False,
                    "error": f"Unsupported resource type for cleanup: {request.resource_type}",
                }

        except Exception as exc:
            return {
                "ok": False,
                "resource_type": request.resource_type,
                "name": request.name,
                "resource_id": request.resource_id,
                "deleted": False,
                "error": str(exc)[:2000],
            }

        return {
            "ok": True,
            "resource_type": request.resource_type,
            "name": request.name,
            "resource_id": request.resource_id,
            "deleted": True,
            "error": None,
        }

    def list_subnets(self, region: str | None = None) -> dict[str, Any]:
        """List all VNets and their subnets across all resource groups."""
        subnets: list[dict[str, Any]] = []

        for rg in self.resources.resource_groups.list():
            try:
                for vnet in self.network.virtual_networks.list(rg.name):
                    vnet_region = str(getattr(vnet, "location", "") or "").casefold()
                    if region and vnet_region and vnet_region != region.casefold():
                        continue
                    vnet_subnets = getattr(vnet, "subnets", None) or []
                    for subnet in vnet_subnets:
                        if (subnet.name or "").casefold() == "gatewaysubnet":
                            continue
                        addr = getattr(subnet, "address_prefix", None)
                        subnets.append({
                            "id": subnet.id,
                            "name": subnet.name,
                            "vnet_name": vnet.name,
                            "resource_group": rg.name,
                            "address_prefix": addr,
                            "region": getattr(vnet, "location", None),
                        })
            except Exception:
                pass

        return {"ok": True, "subnets": subnets, "error": None}

    def _state(self, job: JobRequest) -> dict[str, Any]:
        instance = self.compute.virtual_machines.instance_view(job.vm.resource_group, job.vm.name)
        power = next((s.code.split("/", 1)[1] for s in instance.statuses if s.code.startswith("PowerState/")), "unknown")
        return {
            "external_id": job.vm.external_id,
            "status": {"running": "running", "deallocated": "stopped", "stopped": "stopped"}.get(power, power),
            "provider": "azure",
        }

    def estimate_price(self, request: "EstimatePriceRequest") -> dict[str, Any]:
        """Fetch retail pay-as-you-go prices from the Azure Retail Prices API.

        Queries the public API for the VM size (Linux compute hours) and
        managed disk price in the given region. Returns a breakdown and
        estimated monthly total.
        """
        import requests as http_requests

        region = request.region.lower()
        size = request.size
        currency = "USD"
        breakdown: list[dict[str, Any]] = []

        # --- Compute (Linux VM, pay-as-you-go) ---
        compute_filter = (
            f"serviceName eq 'Virtual Machines' "
            f"and armRegionName eq '{region}' "
            f"and armSkuName eq '{size}' "
            f"and priceType eq 'Consumption' "
            f"and productName like '%Linux%'"
        )
        compute_url = "https://prices.azure.com/api/retail/prices"
        compute_hourly: float | None = None

        try:
            resp = http_requests.get(
                compute_url,
                params={"$filter": compute_filter, "currencyCode": currency},
                timeout=15,
            )
            resp.raise_for_status()
            items = resp.json().get("Items", [])
            # Filter to the cheapest Linux compute entry (sometimes multiple
            # entries exist for different product families)
            linux_items = [i for i in items if "windows" not in i.get("productName", "").lower()]
            if linux_items:
                # Prefer entries with explicit unit price > 0
                priced = [i for i in linux_items if i.get("unitPrice", 0) > 0]
                best = min(priced or linux_items, key=lambda i: i.get("unitPrice", float("inf")))
                compute_hourly = float(best.get("unitPrice", 0))
        except Exception:
            pass  # compute_hourly stays None

        if compute_hourly is not None and compute_hourly > 0:
            compute_subtotal = round(compute_hourly * request.hours, 4)
            breakdown.append({
                "item": f"{size} Linux compute",
                "unit": "hour",
                "quantity": request.hours,
                "unit_price": round(compute_hourly, 6),
                "subtotal": compute_subtotal,
                "currency": currency,
            })
        else:
            # Fallback: use a coarse estimate based on vCPU count
            compute_hourly = self._fallback_compute_price(size)
            if compute_hourly:
                compute_subtotal = round(compute_hourly * request.hours, 4)
                breakdown.append({
                    "item": f"{size} compute (estimated)",
                    "unit": "hour",
                    "quantity": request.hours,
                    "unit_price": round(compute_hourly, 6),
                    "subtotal": compute_subtotal,
                    "currency": currency,
                    "note": "Fallback estimate; retail API returned no match.",
                })

        # --- Managed disk (Standard SSD, E4) ---
        disk_filter = (
            f"serviceName eq 'Storage' "
            f"and armRegionName eq '{region}' "
            f"and productName eq 'Standard SSD Managed Disks' "
            f"and skuName eq 'E4 LRS' "
            f"and priceType eq 'Consumption'"
        )
        disk_monthly_per_gb: float | None = None
        try:
            resp = http_requests.get(
                compute_url,
                params={"$filter": disk_filter, "currencyCode": currency},
                timeout=15,
            )
            resp.raise_for_status()
            items = resp.json().get("Items", [])
            if items:
                disk_monthly_per_gb = float(items[0].get("unitPrice", 0))
        except Exception:
            pass

        # Default disk price if API fails
        if disk_monthly_per_gb is None or disk_monthly_per_gb <= 0:
            disk_monthly_per_gb = 0.05  # rough USD estimate for Standard SSD

        disk_subtotal = round(disk_monthly_per_gb * request.os_disk_gb, 4)
        breakdown.append({
            "item": f"OS disk {request.os_disk_gb} GB (Standard SSD)",
            "unit": "GB-month",
            "quantity": request.os_disk_gb,
            "unit_price": round(disk_monthly_per_gb, 6),
            "subtotal": disk_subtotal,
            "currency": currency,
        })

        total = round(sum(b["subtotal"] for b in breakdown), 4)

        return {
            "ok": True,
            "region": region,
            "size": size,
            "os_disk_gb": request.os_disk_gb,
            "hours": request.hours,
            "total_monthly": total,
            "currency": currency,
            "breakdown": breakdown,
            "price_type": "retail",
            "disclaimer": (
                "Retail pay-as-you-go estimate. Does not include networking, "
                "backup, software licensing, or reservation discounts."
            ),
        }

    @staticmethod
    def _fallback_compute_price(size: str) -> float | None:
        """Coarse fallback estimate based on vCPU count parsed from the SKU name."""
        import re
        match = re.search(r"(\d+)s?", size)
        if not match:
            return None
        vcpus = int(match.group(1))
        # Rough avg: $0.04–$0.12 per vCPU-hour depending on series
        return round(vcpus * 0.06, 6)

    def fetch_costs(self, request: CostExportRequest) -> dict[str, Any]:
        """Query actual costs from the Azure Cost Management API.

        Uses the REST API directly with a bearer token from the service
        principal credential. Groups by day and service for a line-item view.
        """
        import requests as http_requests
        from datetime import date, timedelta

        end_date = date.today()
        start_date = end_date - timedelta(days=request.days)
        scope = f"/subscriptions/{self.subscription_id}"

        # Obtain a bearer token from the credential
        token = self._identity.get_token("https://management.azure.com/.default")
        headers = {
            "Authorization": f"Bearer {token.token}",
            "Content-Type": "application/json",
        }

        body = {
            "type": "ActualCost",
            "timeframe": "Custom",
            "timePeriod": {
                "from": start_date.isoformat(),
                "to": end_date.isoformat(),
            },
            "dataset": {
                "granularity": "Daily",
                "aggregation": {
                    "totalCost": {
                        "name": "PreTaxCost",
                        "function": "Sum",
                    }
                },
                "grouping": [
                    {"type": "Dimension", "name": "ServiceName"},
                    {"type": "Dimension", "name": "ResourceId"},
                    {"type": "Dimension", "name": "ResourceGroupName"},
                    {"type": "Dimension", "name": "MeterCategory"},
                    {"type": "Dimension", "name": "ResourceLocation"},
                ],
            },
        }

        try:
            resp = http_requests.post(
                f"https://management.azure.com{scope}/providers/Microsoft.CostManagement/query?api-version=2023-03-01",
                headers=headers,
                json=body,
                timeout=30,
            )
            resp.raise_for_status()
            data = resp.json()
        except Exception as exc:
            return {
                "ok": False,
                "subscription_id": self.subscription_id,
                "date_range_start": start_date.isoformat(),
                "date_range_end": end_date.isoformat(),
                "total_cost": 0.0,
                "line_items": [],
                "error": f"Cost Management API request failed: {exc}",
            }

        rows = data.get("properties", {}).get("rows", [])
        columns = [c.get("name", "") for c in data.get("properties", {}).get("columns", [])]

        line_items: list[dict[str, Any]] = []
        total = 0.0

        # Column order from API depends on grouping order:
        # PreTaxCost, UsageDate, ServiceName, ResourceId, ResourceGroupName,
        # MeterCategory, ResourceLocation, Currency
        for row in rows:
            item: dict[str, Any] = dict(zip(columns, row))
            cost = float(item.get("PreTaxCost", 0))
            usage_date = str(item.get("UsageDate", ""))
            resource_id = item.get("ResourceId") or None
            resource_name = resource_id.split("/")[-1] if resource_id else None
            resource_group = item.get("ResourceGroupName") or None

            line_items.append({
                "date": usage_date[:10] if usage_date else "",
                "service_name": item.get("ServiceName", "Unknown"),
                "service_category": item.get("MeterCategory", "Unknown"),
                "resource_id": resource_id,
                "resource_name": resource_name,
                "resource_group": resource_group,
                "region": item.get("ResourceLocation") or None,
                "meter": None,
                "unit_of_measure": None,
                "quantity": 0.0,
                "cost_usd": round(cost, 6),
                "currency": item.get("Currency", "USD"),
                "tags": None,
            })
            total += cost

        return {
            "ok": True,
            "subscription_id": self.subscription_id,
            "date_range_start": start_date.isoformat(),
            "date_range_end": end_date.isoformat(),
            "total_cost": round(total, 4),
            "currency": "USD",
            "line_items": line_items,
        }
