from typing import Any, Literal

from pydantic import BaseModel, ConfigDict, Field


class Credentials(BaseModel):
    tenant_id: str | None = None
    subscription_id: str | None = None
    client_id: str | None = None
    client_secret: str | None = None
    aws_role_arn: str | None = Field(default=None, max_length=2048, pattern=r"^arn:aws(?:-[a-z0-9-]+)?:iam::\d{12}:role/[A-Za-z0-9+=,.@_/-]+$")
    aws_trust_anchor_arn: str | None = Field(default=None, max_length=2048, pattern=r"^arn:aws(?:-[a-z0-9-]+)?:rolesanywhere:[a-z]{2}(?:-[a-z0-9]+)+-\d:\d{12}:trust-anchor/[A-Za-z0-9-]+$")
    aws_profile_arn: str | None = Field(default=None, max_length=2048, pattern=r"^arn:aws(?:-[a-z0-9-]+)?:rolesanywhere:[a-z]{2}(?:-[a-z0-9]+)+-\d:\d{12}:profile/[A-Za-z0-9-]+$")
    # GCP fields
    gcp_project_id: str | None = None
    gcp_service_account_key: str | None = None  # service account JSON key content


class VmSpec(BaseModel):
    name: str
    external_id: str | None = None
    region: str
    resource_group: str
    size: str
    image: str
    os_disk_gb: int = Field(ge=8)
    network: dict[str, Any] | None = None
    run_ansible: bool = False


class JobRequest(BaseModel):
    job_id: int
    idempotency_key: str | None = None
    action: Literal["create", "start", "stop", "restart", "delete", "sync", "compensate"]
    provider: Literal["azure", "aws", "gcp", "mock"]
    credentials: Credentials
    vm: VmSpec
    compensate_resources: list[dict[str, Any]] | None = None


class JobResponse(BaseModel):
    ok: bool = True
    job_id: int
    result: dict[str, Any]
    resources: list[dict[str, Any]] = Field(default_factory=list)


class AutomationStep(BaseModel):
    key: str = Field(min_length=2, max_length=64, pattern=r"^[a-z][a-z0-9_]+$")
    name: str = Field(min_length=1, max_length=128)
    type: Literal["guest_ready", "ansible", "health_check"]
    timeout_seconds: int = Field(ge=10, le=900, default=600)
    config: dict[str, Any] = Field(default_factory=dict)


class AutomationValidationRequest(BaseModel):
    steps: list[AutomationStep] = Field(min_length=1, max_length=20)


class AutomationValidationResponse(BaseModel):
    ok: bool = True
    checks: list[dict[str, Any]] = Field(default_factory=list)


class AutomationRunRequest(BaseModel):
    job_id: int | None = None
    provider: Literal["azure", "aws", "gcp", "mock"]
    host: str = Field(min_length=1, max_length=255)
    remote_user: str = Field(min_length=1, max_length=64, pattern=r"^[a-zA-Z_][a-zA-Z0-9_.-]*$")
    credentials: Credentials | None = None
    resource_group: str | None = Field(default=None, min_length=1, max_length=90)
    vm_name: str | None = Field(default=None, min_length=1, max_length=64)
    requires_ssh_key: bool = False
    step: AutomationStep


class AutomationRunResponse(BaseModel):
    ok: bool = True
    changed: bool = False
    output: str = ""
    declared_outputs: dict[str, Any] = Field(default_factory=dict)
    details: dict[str, Any] = Field(default_factory=dict)


class AutomationSshKeyStatus(BaseModel):
    configured: bool
    fingerprint: str | None = None
    message: str


class RemoteCommandRequest(BaseModel):
    provider: Literal["azure"]
    credentials: Credentials
    resource_group: str
    vm_name: str
    command: str = Field(min_length=1, max_length=4000)


class RemoteCommandResponse(BaseModel):
    ok: bool = True
    output: str


class VmSizeCatalogRequest(BaseModel):
    provider: Literal["azure", "aws", "gcp"]
    credentials: Credentials
    location: str = Field(min_length=2, max_length=100, pattern=r"^[a-z0-9-]+$")
    zone: str | None = Field(default=None, min_length=1, max_length=20, pattern=r"^[a-zA-Z0-9-]+$")


class VmSizeOption(BaseModel):
    name: str
    family: str | None = None
    vcpus: int | float | None = None
    memory_gb: int | float | None = None
    zones: list[str] = Field(default_factory=list)


class VmSizeCatalogResponse(BaseModel):
    location: str
    zone: str | None = None
    sizes: list[VmSizeOption]


class PreflightRequest(BaseModel):
    provider: Literal["azure", "aws", "gcp"]
    credentials: Credentials
    location: str = Field(min_length=2, max_length=100, pattern=r"^[a-z0-9-]+$")
    resource_group: str = Field(default="", max_length=90)
    size: str = Field(min_length=1, max_length=100)
    image: str = Field(default="", min_length=0, max_length=255)
    subnet_id: str = Field(default="", max_length=1000)
    security_group_id: str | None = Field(default=None, pattern=r"^sg-[a-f0-9]{8,17}$")
    key_name: str | None = Field(default=None, min_length=1, max_length=255)
    public_ip: bool = False
    ingress: list[dict[str, Any]] = Field(default_factory=list, max_length=10)
    zone: str | None = Field(default=None, min_length=1, max_length=20, pattern=r"^[a-zA-Z0-9-]+$")


class PreflightCheck(BaseModel):
    key: str
    label: str
    status: Literal["pass", "fail", "warning"]
    message: str
    details: dict[str, Any] = Field(default_factory=dict)


class PreflightResponse(BaseModel):
    ok: bool
    checks: list[PreflightCheck]


class DiscoveryRequest(BaseModel):
    provider: Literal["azure", "aws", "gcp"]
    credentials: Credentials
    region: str | None = Field(default=None, min_length=2, max_length=100, pattern=r"^[a-z0-9-]+$")


class DiscoveredResource(BaseModel):
    resource_type: str  # virtual_machine, disk, network_interface, public_ip_address
    external_id: str
    name: str
    resource_group: str
    region: str
    status: str | None = None
    size: str | None = None
    image: str | None = None
    os_disk_gb: int | None = None
    private_ip: str | None = None
    public_ip: str | None = None
    tags: dict[str, str] = Field(default_factory=dict)
    raw: dict[str, Any] | None = None


class DiscoveryResponse(BaseModel):
    ok: bool = True
    resources: list[DiscoveredResource]
    resource_groups_scanned: int = 0
    total_discovered: int = 0
    error: str | None = None


class DriftDetectRequest(BaseModel):
    provider: Literal["azure", "aws", "gcp"]
    credentials: Credentials
    external_id: str = Field(min_length=1)
    resource_group: str = Field(min_length=1)
    vm_name: str = Field(min_length=1)
    desired_state: dict[str, Any] | None = None


class DriftField(BaseModel):
    field: str
    label: str
    desired: Any | None = None
    observed: Any | None = None
    drifted: bool = False


class DriftDetectResponse(BaseModel):
    ok: bool = True
    external_id: str
    identity_verified: bool = False
    vm_name: str
    drift_status: Literal["in_sync", "drifted", "unknown"]
    observed_state: dict[str, Any] = Field(default_factory=dict)
    drifted_fields: list[DriftField] = Field(default_factory=list)
    error: str | None = None


class OrphanDetectRequest(BaseModel):
    provider: Literal["azure"]
    credentials: Credentials


class OrphanedResource(BaseModel):
    resource_type: str  # managed_disk, network_interface, public_ip_address
    name: str
    resource_id: str
    resource_group: str
    region: str | None = None
    status: str | None = None  # provisioning state
    size_gb: int | None = None  # for managed disks
    sku: str | None = None
    ip_address: str | None = None  # for public IPs
    created_in_provider_at: str | None = None
    monthly_cost_estimate: float | None = None
    raw: dict[str, Any] | None = None


class OrphanDetectResponse(BaseModel):
    ok: bool = True
    resources: list[OrphanedResource]
    resource_groups_scanned: int = 0
    total_orphaned: int = 0
    error: str | None = None


class OrphanCleanupRequest(BaseModel):
    provider: Literal["azure"]
    credentials: Credentials
    resource_type: str
    resource_id: str
    resource_group: str
    name: str


class OrphanCleanupResponse(BaseModel):
    ok: bool = True
    resource_type: str
    name: str
    resource_id: str
    deleted: bool
    error: str | None = None


class SubnetListRequest(BaseModel):
    provider: Literal["azure", "aws", "gcp"]
    credentials: Credentials
    region: str | None = None  # AWS region for subnet filtering


class SubnetOption(BaseModel):
    id: str  # full Azure resource ID
    name: str
    vnet_name: str
    resource_group: str
    address_prefix: str | None = None
    region: str | None = None


class SubnetListResponse(BaseModel):
    ok: bool = True
    subnets: list[SubnetOption]
    error: str | None = None


class SecurityGroupListRequest(BaseModel):
    provider: Literal["aws"]
    credentials: Credentials
    region: str | None = None  # AWS region for security-group filtering


class SecurityGroupOption(BaseModel):
    id: str
    name: str
    description: str = ""
    vpc_id: str = ""


class SecurityGroupListResponse(BaseModel):
    ok: bool = True
    security_groups: list[SecurityGroupOption]
    error: str | None = None


# ── Price estimate ──────────────────────────────────────────────────────────

class EstimatePriceRequest(BaseModel):
    provider: Literal["azure"]
    credentials: Credentials
    region: str = Field(min_length=2, max_length=100, pattern=r"^[a-z0-9-]+$")
    size: str = Field(min_length=1, max_length=100)
    os_disk_gb: int = Field(ge=1, le=32767)
    hours: int = Field(ge=1, le=8760, default=730)  # ~1 month


class PriceBreakdown(BaseModel):
    item: str           # e.g. "compute", "os_disk"
    unit: str           # e.g. "hour", "GB-month"
    quantity: int | float
    unit_price: float
    subtotal: float
    currency: str = "USD"


class EstimatePriceResponse(BaseModel):
    ok: bool = True
    region: str
    size: str
    os_disk_gb: int
    hours: int
    total_monthly: float
    currency: str = "USD"
    breakdown: list[PriceBreakdown] = Field(default_factory=list)
    price_type: str = "retail"    # "retail" or "negotiated"
    disclaimer: str = "Retail pay-as-you-go estimate. Does not include networking, backup, or software licensing."
    error: str | None = None


# ── Cost export / actual cost ingestion ─────────────────────────────────────

class CostExportRequest(BaseModel):
    provider: Literal["azure"]
    credentials: Credentials
    days: int = Field(ge=1, le=90, default=30)  # how many days back to query


class CostLineItem(BaseModel):
    date: str                              # YYYY-MM-DD
    service_name: str                      # e.g. "Virtual Machines", "Storage"
    service_category: str                  # e.g. "Compute", "Storage"
    resource_id: str | None = None         # Azure resource ID
    resource_name: str | None = None       # friendly name
    resource_group: str | None = None
    region: str | None = None
    meter: str | None = None               # meter name
    unit_of_measure: str | None = None
    quantity: float = 0.0
    cost_usd: float = 0.0
    currency: str = "USD"
    tags: dict[str, str] | None = None


class CostExportResponse(BaseModel):
    ok: bool = True
    subscription_id: str
    date_range_start: str
    date_range_end: str
    total_cost: float = 0.0
    currency: str = "USD"
    line_items: list[CostLineItem] = Field(default_factory=list)
    error: str | None = None


class CliExecuteRequest(BaseModel):
    command: str
    provider: str | None = None
    subscription_id: str | None = None
    tenant_id: str | None = None
    client_id: str | None = None
    client_secret: str | None = None
    # AWS IAM Roles Anywhere fields. The certificate and private key remain
    # mounted in the worker; callers provide only non-secret resource ARNs.
    aws_role_arn: str | None = Field(default=None, max_length=2048, pattern=r"^arn:aws(?:-[a-z0-9-]+)?:iam::\d{12}:role/[A-Za-z0-9+=,.@_/-]+$")
    aws_trust_anchor_arn: str | None = Field(default=None, max_length=2048, pattern=r"^arn:aws(?:-[a-z0-9-]+)?:rolesanywhere:[a-z0-9-]+:\d{12}:trust-anchor/[A-Za-z0-9-]+$")
    aws_profile_arn: str | None = Field(default=None, max_length=2048, pattern=r"^arn:aws(?:-[a-z0-9-]+)?:rolesanywhere:[a-z0-9-]+:\d{12}:profile/[A-Za-z0-9-]+$")
    # GCP fields
    gcp_project_id: str | None = None
    gcp_service_account_key: str | None = None
    timeout_seconds: int = Field(default=300, ge=10, le=3600)


class CliExecuteResponse(BaseModel):
    success: bool
    exit_code: int
    stdout: str
    stderr: str | None = None
    error: str | None = None


class WireGuardUpRequest(BaseModel):
    config: str = Field(min_length=1, max_length=20000)
    interface: str = Field(default="wg0", pattern=r"^[a-zA-Z0-9_-]{1,15}$")


class WireGuardResponse(BaseModel):
    success: bool
    exit_code: int = 0
    stdout: str = ""
    stderr: str | None = None
    error: str | None = None


class IacDiagnosticsResponse(BaseModel):
    available: bool
    version: str | None = None
    exit_code: int | None = None
    executable: str = "tofu"
    workspace_root: str
    plugin_cache: str
    error: str | None = None


class WorkloadNatRequest(BaseModel):
    """Enable or disable workload-subnet NAT on a WireGuard router VM."""
    enabled: bool
    provider: str = Field(pattern=r"^(azure|aws|gcp)$")
    credentials: Credentials = Field(default_factory=Credentials)
    # Router reachability — the worker reaches the router through its
    # WireGuard tunnel IP (the tunnel must already be up).
    router_tunnel_ip: str
    router_ssh_user: str = "intelliconops"
    # Override the default SSH private key path (needed for AWS which uses
    # a different key pair than the automation key).
    ssh_key_path: str | None = None
    # The subnet whose traffic should be NAT'd (e.g. 10.0.0.0/24 for Azure).
    # It is interpolated into router and cloud commands, so only a CIDR is accepted.
    workload_subnet: str = Field(pattern=r"^(?:\d{1,3}\.){3}\d{1,3}/\d{1,2}$")
    # Cloud-specific fields used to update route tables outside the VM
    cloud_config: dict[str, str] = Field(default_factory=dict)


class WorkloadNatResponse(BaseModel):
    success: bool
    enabled: bool | None = None
    message: str = ""
    details: dict[str, Any] = Field(default_factory=dict)


class IacValidationRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    tenant_id: str = Field(min_length=1, max_length=64, pattern=r"^[A-Za-z0-9][A-Za-z0-9_-]*$")
    deployment_id: str = Field(min_length=1, max_length=64, pattern=r"^[A-Za-z0-9][A-Za-z0-9_-]*$")
    module_key: str = Field(min_length=3, max_length=128, pattern=r"^[a-z][a-z0-9_-]*(/[a-z][a-z0-9_-]*){1,3}$")
    module_version: str = Field(min_length=5, max_length=32, pattern=r"^[0-9]+\.[0-9]+\.[0-9]+$")
    module_source_checksum: str | None = Field(default=None, pattern=r"^[a-f0-9]{64}$")
    provider: Literal["azure", "aws", "gcp", "mock"]
    credentials: Credentials = Field(default_factory=Credentials)
    inputs: dict[str, Any] = Field(default_factory=dict)


class IacValidationResponse(BaseModel):
    ok: bool
    opentofu_version: str | None = None
    steps: dict[str, dict[str, Any] | None] = Field(default_factory=dict)
    diagnostics: list[dict[str, Any]] = Field(default_factory=list)
    error_code: str | None = None


class IacPlanRequest(IacValidationRequest):
    run_id: str = Field(min_length=1, max_length=64, pattern=r"^[A-Za-z0-9][A-Za-z0-9_-]*$")


class IacPlanResponse(IacValidationResponse):
    plan: dict[str, Any] | None = None
    plan_hash: str | None = None
    saved_plan_reference: str | None = None
    plan_json_reference: str | None = None


class IacDriftRequest(IacPlanRequest):
    pass


class IacDriftResponse(IacValidationResponse):
    plan: dict[str, Any] | None = None
    plan_json_reference: str | None = None


class IacDestroyPlanRequest(IacPlanRequest):
    pass


class IacDestroyPlanResponse(IacPlanResponse):
    pass


class IacApplyRequest(IacValidationRequest):
    plan_run_id: str = Field(min_length=1, max_length=64, pattern=r"^[A-Za-z0-9][A-Za-z0-9_-]*$")
    apply_run_id: str = Field(min_length=1, max_length=64, pattern=r"^[A-Za-z0-9][A-Za-z0-9_-]*$")
    expected_plan_hash: str = Field(pattern=r"^[a-f0-9]{64}$")
    saved_plan_reference: str = Field(
        min_length=20,
        max_length=2000,
        pattern=r"^iac-artifact://[A-Za-z0-9][A-Za-z0-9_/-]*\.enc$",
    )


class IacApplyResponse(BaseModel):
    ok: bool
    opentofu_version: str | None = None
    steps: dict[str, dict[str, Any] | None] = Field(default_factory=dict)
    outputs: dict[str, Any] = Field(default_factory=dict)
    resources: list[dict[str, Any]] = Field(default_factory=list)
    state_reference: str | None = None
    error_code: str | None = None
    diagnostics: list[dict[str, Any]] = Field(default_factory=list)


class IacDestroyApplyRequest(IacApplyRequest):
    pass
