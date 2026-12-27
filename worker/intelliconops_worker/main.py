import asyncio
import hmac
import json
import logging
import os
import re
import shlex
import shutil
import subprocess
import tempfile
import threading
import time
from pathlib import Path

from azure.core.exceptions import AzureError
from fastapi import Depends, FastAPI, Header, HTTPException, Query, Request, WebSocket
from fastapi.responses import JSONResponse
from starlette.concurrency import run_in_threadpool

from intelliconops_worker.ansible import (
    AutomationCancelledError,
    AutomationConnectivityError,
    TargetMissingError,
    check_http,
    collect_vm_facts,
    run_baseline,
    run_playbook,
    validate_automation_target,
    validate_playbook,
    wait_for_guest,
)
from intelliconops_worker.errors import provider_error
from intelliconops_worker.models import (
    CliExecuteRequest,
    CliExecuteResponse,
    CostExportRequest,
    CostExportResponse,
    AutomationRunRequest,
    AutomationRunResponse,
    AutomationSshKeyStatus,
    AutomationValidationRequest,
    AutomationValidationResponse,
    DiscoveryRequest,
    DiscoveryResponse,
    DriftDetectRequest,
    DriftDetectResponse,
    EstimatePriceRequest,
    EstimatePriceResponse,
    JobRequest,
    JobResponse,
    IacDiagnosticsResponse,
    IacDestroyApplyRequest,
    IacDestroyPlanRequest,
    IacDestroyPlanResponse,
    IacDriftRequest,
    IacDriftResponse,
    IacPlanRequest,
    IacPlanResponse,
    IacApplyRequest,
    IacApplyResponse,
    IacValidationRequest,
    IacValidationResponse,
    OrphanCleanupRequest,
    OrphanCleanupResponse,
    OrphanDetectRequest,
    OrphanDetectResponse,
    PreflightRequest,
    PreflightResponse,
    RemoteCommandRequest,
    RemoteCommandResponse,
    SecurityGroupListRequest,
    SecurityGroupListResponse,
    SubnetListRequest,
    SubnetListResponse,
    VmSizeCatalogRequest,
    VmSizeCatalogResponse,
    WireGuardResponse,
    WireGuardUpRequest,
    WorkloadNatRequest,
    WorkloadNatResponse,
)
from intelliconops_worker.ssh_keys import automation_ssh_key_status, ensure_automation_ssh_key
from intelliconops_worker.ssh_console import (
    DEFAULT_COLS,
    DEFAULT_ROWS,
    PtyProcess,
    build_ssh_command,
    parse_client_event,
    terminal_dimensions,
    terminal_environment,
)
from intelliconops_worker.iac import CommandRunnerError, ModuleCatalog, ModuleCatalogError, OpenTofuExecutor
from intelliconops_worker.iac.module_catalog import source_manifest
from intelliconops_worker.iac.module_inputs import ModuleInputValidator
from intelliconops_worker.providers.azure import AzureProvider
from intelliconops_worker.providers.mock import MockProvider
from intelliconops_worker.wireguard_config import normalize_client_config
from intelliconops_worker import trace_context
from intelliconops_worker.execution_grants import require_execution_grant, verify_grant, consume_grant

logger = logging.getLogger("intelliconops_worker")


def automation_private_key_path(provider: str) -> str | None:
    """Resolve a provider key from worker-owned configuration, never request input."""
    if provider == "aws":
        return os.getenv("AWS_WORKLOAD_SSH_PRIVATE_KEY_FILE", "/workspace/aws/intelliconops-key.pem")

    return os.getenv("ANSIBLE_PRIVATE_KEY_FILE")

# Configure root logger with trace-context-aware formatting
_formatter = logging.Formatter(
    '{"timestamp":"%(asctime)s","level":"%(levelname)s","message":"%(message)s","trace_id":"%(trace_id)s","span_id":"%(span_id)s"}',
    datefmt="%Y-%m-%dT%H:%M:%S",
)


class _TraceFilter(logging.Filter):
    def filter(self, record: logging.LogRecord) -> bool:
        record.trace_id = trace_context.short_trace_id()  # type: ignore[attr-defined]
        record.span_id = trace_context.short_span_id()  # type: ignore[attr-defined]
        return True


_handler = logging.StreamHandler()
_handler.setFormatter(_formatter)
_handler.addFilter(_TraceFilter())
logging.getLogger().handlers = [_handler]
logging.getLogger().setLevel(logging.INFO)

app = FastAPI(title="IntelliconOps Worker", version="1.0.0")


@app.on_event("startup")
def auto_start_wireguard():
    """Bring up every WireGuard interface that has a config file in /etc/wireguard."""
    wg_dir = Path("/etc/wireguard")
    conf_files = sorted(wg_dir.glob("*.conf"))
    if not conf_files:
        return
    for conf in conf_files:
        iface = conf.stem  # e.g. wg0, wg15
        normalized_config = normalize_client_config(conf.read_text())
        if normalized_config != conf.read_text():
            conf.write_text(normalized_config)
            conf.chmod(0o600)
        try:
            show = subprocess.run(f"wg show {iface}", shell=True, capture_output=True, text=True, timeout=10)
            if show.returncode == 0 and f"interface: {iface}" in (show.stdout or ""):
                logger.info("WireGuard %s already up, skipping.", iface)
                continue
        except Exception:
            pass
        try:
            logger.info("Bringing up %s from %s.", iface, conf)
            up = subprocess.run(f"wg-quick up {iface}", shell=True, capture_output=True, text=True, timeout=30)
            if up.returncode == 0:
                logger.info("WireGuard %s started successfully.", iface)
            else:
                logger.warning("wg-quick up %s failed: %s", iface, up.stderr.strip())
        except Exception as exc:
            logger.warning("Could not auto-start %s: %s", iface, exc)


@app.middleware("http")
async def trace_middleware(request: Request, call_next):
    """Extract incoming trace headers and attach them to the response."""
    trace_id = request.headers.get("X-Trace-Id")
    span_id = request.headers.get("X-Span-Id")
    trace_context.set_trace_context(trace_id, span_id)

    response = await call_next(request)

    for key, value in trace_context.response_headers().items():
        response.headers[key] = value

    return response

# In-memory idempotency cache: maps key → (JobResponse, expiry_timestamp).
# A TTL-limited dict prevents the worker from re-executing the same logical
# operation when Laravel retries a job that already succeeded on the provider
# but the HTTP response was lost.
_idempotency_cache: dict[str, tuple[JobResponse, float]] = {}
_idempotency_lock = threading.Lock()
_IDEMPOTENCY_TTL_SECONDS = 3600  # 1 hour
_automation_cancel_events: dict[int, threading.Event] = {}
_automation_cancel_lock = threading.Lock()


def _idempotency_get(key: str) -> JobResponse | None:
    """Return a cached response for *key* if it is still valid."""
    with _idempotency_lock:
        entry = _idempotency_cache.get(key)
        if entry is None:
            return None
        response, expiry = entry
        if time.monotonic() > expiry:
            del _idempotency_cache[key]
            return None
        return response


def _idempotency_set(key: str, response: JobResponse) -> None:
    """Store *response* under *key* with a TTL."""
    with _idempotency_lock:
        _idempotency_cache[key] = (response, time.monotonic() + _IDEMPOTENCY_TTL_SECONDS)
        # Keep the cache bounded: evict oldest entries if over 10 000.
        if len(_idempotency_cache) > 10000:
            oldest = sorted(_idempotency_cache.items(), key=lambda kv: kv[1][1])[:1000]
            for k, _ in oldest:
                _idempotency_cache.pop(k, None)


def require_token(authorization: str | None = Header(default=None)) -> None:
    expected = os.getenv("INTELLICONOPS_WORKER_TOKEN", "")
    supplied = (authorization or "").removeprefix("Bearer ")
    if not expected or not hmac.compare_digest(expected, supplied):
        raise HTTPException(status_code=401, detail="Invalid worker token")


def iac_diagnostics() -> dict[str, object]:
    try:
        executor = OpenTofuExecutor()
        diagnostics = executor.diagnostics()
        return {
            **diagnostics,
            "executable": executor.runner.executable,
            "workspace_root": str(executor.workspaces.root),
            "plugin_cache": str(executor.plugin_cache),
        }
    except (OSError, ValueError) as exception:
        return {
            "available": False,
            "version": None,
            "executable": "tofu",
            "workspace_root": os.getenv("INTELLICONOPS_IAC_ROOT", "/var/lib/intelliconops/iac"),
            "plugin_cache": os.getenv("TF_PLUGIN_CACHE_DIR", "/var/cache/intelliconops/tofu/plugins"),
            "error": str(exception),
        }


@app.get("/health")
def health() -> dict[str, object]:
    diagnostics = iac_diagnostics()
    return {
        "status": "ok" if diagnostics["available"] else "degraded",
        "version": app.version,
        "opentofu": diagnostics,
    }


@app.get(
    "/v1/diagnostics/iac",
    response_model=IacDiagnosticsResponse,
    dependencies=[Depends(require_token)],
)
def get_iac_diagnostics() -> IacDiagnosticsResponse:
    return IacDiagnosticsResponse(**iac_diagnostics())


@app.get("/v1/iac/module-source", dependencies=[Depends(require_token)])
def get_iac_module_source(module_key: str, module_version: str) -> dict:
    """Read only the supported, image-controlled Blueprint module source."""
    if module_key not in {"aws/linux_vm", "azure/linux_vm", "gcp/linux_vm"} or module_version != "1.0.0":
        raise HTTPException(status_code=404, detail="OpenTofu module source is not available.")
    try:
        files = ModuleCatalog().files(module_key, module_version)
        return {"module_key": module_key, "module_version": module_version, **source_manifest(files)}
    except (ModuleCatalogError, OSError, UnicodeError) as exception:
        raise HTTPException(status_code=422, detail="Controlled OpenTofu module source cannot be read.") from exception


@app.post(
    "/v1/iac/validate",
    response_model=IacValidationResponse,
    dependencies=[Depends(require_token)],
)
def validate_iac(request: IacValidationRequest) -> IacValidationResponse:
    """Validate one image-controlled module; request-supplied HCL is never accepted."""
    try:
        files = ModuleCatalog().files(request.module_key, request.module_version, request.module_source_checksum)
        variables = ModuleInputValidator().validate(
            request.module_key, request.module_version, request.inputs, request.provider,
            request.credentials.subscription_id or request.credentials.gcp_project_id,
        )
        executor = OpenTofuExecutor()
        result = executor.validate_configuration(
            tenant_id=request.tenant_id,
            deployment_id=request.deployment_id,
            files=files,
            variables=variables,
            provider=request.provider,
            credentials=request.credentials,
        )
        summary = result.public_summary()
        diagnostics = executor.diagnostics()
        return IacValidationResponse(
            **summary,
            opentofu_version=diagnostics.get("version"),
        )
    except ModuleCatalogError as exception:
        raise HTTPException(
            status_code=422,
            detail={"code": "IAC_MODULE_NOT_ALLOWED", "message": str(exception)},
        ) from exception
    except CommandRunnerError as exception:
        raise HTTPException(
            status_code=503,
            detail={"code": "IAC_EXECUTION_UNAVAILABLE", "message": str(exception)},
        ) from exception
    except (OSError, TypeError, ValueError) as exception:
        raise HTTPException(
            status_code=422,
            detail={"code": "IAC_VALIDATION_REQUEST_INVALID", "message": str(exception)},
        ) from exception


@app.post(
    "/v1/iac/plan",
    response_model=IacPlanResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
@app.post("/governed/v1/iac/plan", response_model=IacPlanResponse, dependencies=[Depends(require_token), Depends(require_execution_grant)])
def plan_iac(request: IacPlanRequest) -> IacPlanResponse:
    """Generate and parse an encrypted saved plan from a controlled module."""
    try:
        files = ModuleCatalog().files(request.module_key, request.module_version, request.module_source_checksum)
        variables = ModuleInputValidator().validate(
            request.module_key, request.module_version, request.inputs, request.provider,
            request.credentials.subscription_id or request.credentials.gcp_project_id,
        )
        executor = OpenTofuExecutor()
        result = executor.plan_configuration(
            tenant_id=request.tenant_id,
            deployment_id=request.deployment_id,
            run_id=request.run_id,
            files=files,
            variables=variables,
            provider=request.provider,
            credentials=request.credentials,
        )
        summary = result.public_summary()
        diagnostics = executor.diagnostics()
        return IacPlanResponse(**summary, opentofu_version=diagnostics.get("version"))
    except ModuleCatalogError as exception:
        raise HTTPException(
            status_code=422,
            detail={"code": "IAC_MODULE_NOT_ALLOWED", "message": str(exception)},
        ) from exception
    except CommandRunnerError as exception:
        raise HTTPException(
            status_code=503,
            detail={"code": "IAC_EXECUTION_UNAVAILABLE", "message": str(exception)},
        ) from exception
    except (OSError, TypeError, ValueError) as exception:
        raise HTTPException(
            status_code=422,
            detail={"code": "IAC_PLAN_REQUEST_INVALID", "message": str(exception)},
        ) from exception


@app.post(
    "/v1/iac/drift",
    response_model=IacDriftResponse,
    dependencies=[Depends(require_token)],
)
def drift_iac(request: IacDriftRequest) -> IacDriftResponse:
    """Refresh and parse a controlled plan without producing an apply artifact."""
    try:
        files = ModuleCatalog().files(request.module_key, request.module_version, request.module_source_checksum)
        variables = ModuleInputValidator().validate(
            request.module_key, request.module_version, request.inputs, request.provider,
            request.credentials.subscription_id or request.credentials.gcp_project_id,
        )
        executor = OpenTofuExecutor()
        result = executor.plan_configuration(
            tenant_id=request.tenant_id,
            deployment_id=request.deployment_id,
            run_id=request.run_id,
            files=files,
            variables=variables,
            provider=request.provider,
            credentials=request.credentials,
            save_apply_artifact=False,
        )
        summary = result.public_summary()
        diagnostics = executor.diagnostics()
        return IacDriftResponse(
            ok=bool(summary["ok"]),
            opentofu_version=diagnostics.get("version"),
            steps=summary["steps"],
            diagnostics=summary["diagnostics"],
            error_code=summary["error_code"],
            plan=summary["plan"],
            plan_json_reference=summary["plan_json_reference"],
        )
    except ModuleCatalogError as exception:
        raise HTTPException(
            status_code=422,
            detail={"code": "IAC_MODULE_NOT_ALLOWED", "message": str(exception)},
        ) from exception
    except CommandRunnerError as exception:
        raise HTTPException(
            status_code=503,
            detail={"code": "IAC_EXECUTION_UNAVAILABLE", "message": str(exception)},
        ) from exception
    except (OSError, TypeError, ValueError) as exception:
        raise HTTPException(
            status_code=422,
            detail={"code": "IAC_DRIFT_REQUEST_INVALID", "message": str(exception)},
        ) from exception


@app.post(
    "/v1/iac/destroy-plan",
    response_model=IacDestroyPlanResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
@app.post("/governed/v1/iac/destroy-plan", response_model=IacDestroyPlanResponse, dependencies=[Depends(require_token), Depends(require_execution_grant)])
def destroy_plan_iac(request: IacDestroyPlanRequest) -> IacDestroyPlanResponse:
    """Generate an encrypted destroy-only plan from a controlled module."""
    try:
        files = ModuleCatalog().files(request.module_key, request.module_version, request.module_source_checksum)
        variables = ModuleInputValidator().validate(
            request.module_key, request.module_version, request.inputs, request.provider,
            request.credentials.subscription_id or request.credentials.gcp_project_id,
        )
        executor = OpenTofuExecutor()
        result = executor.plan_configuration(
            tenant_id=request.tenant_id,
            deployment_id=request.deployment_id,
            run_id=request.run_id,
            files=files,
            variables=variables,
            provider=request.provider,
            credentials=request.credentials,
            destroy_plan=True,
        )
        summary = result.public_summary()
        diagnostics = executor.diagnostics()
        return IacDestroyPlanResponse(**summary, opentofu_version=diagnostics.get("version"))
    except ModuleCatalogError as exception:
        raise HTTPException(status_code=422, detail={"code": "IAC_MODULE_NOT_ALLOWED", "message": str(exception)}) from exception
    except CommandRunnerError as exception:
        raise HTTPException(status_code=503, detail={"code": "IAC_EXECUTION_UNAVAILABLE", "message": str(exception)}) from exception
    except (OSError, TypeError, ValueError) as exception:
        raise HTTPException(status_code=422, detail={"code": "IAC_DESTROY_PLAN_REQUEST_INVALID", "message": str(exception)}) from exception


@app.post(
    "/v1/iac/apply",
    response_model=IacApplyResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
@app.post("/governed/v1/iac/apply", response_model=IacApplyResponse, dependencies=[Depends(require_token), Depends(require_execution_grant)])
def apply_iac(request: IacApplyRequest) -> IacApplyResponse:
    """Apply exactly one encrypted, hash-verified saved OpenTofu plan."""
    try:
        files = ModuleCatalog().files(request.module_key, request.module_version, request.module_source_checksum)
        variables = ModuleInputValidator().validate(
            request.module_key, request.module_version, request.inputs, request.provider,
            request.credentials.subscription_id or request.credentials.gcp_project_id,
        )
        executor = OpenTofuExecutor()
        result = executor.apply_saved_plan(
            tenant_id=request.tenant_id,
            deployment_id=request.deployment_id,
            plan_run_id=request.plan_run_id,
            apply_run_id=request.apply_run_id,
            files=files,
            variables=variables,
            expected_plan_hash=request.expected_plan_hash,
            saved_plan_reference=request.saved_plan_reference,
            provider=request.provider,
            credentials=request.credentials,
        )
        summary = result.public_summary()
        diagnostics = executor.diagnostics()
        return IacApplyResponse(**summary, opentofu_version=diagnostics.get("version"))
    except ModuleCatalogError as exception:
        raise HTTPException(
            status_code=422,
            detail={"code": "IAC_MODULE_NOT_ALLOWED", "message": str(exception)},
        ) from exception


    except CommandRunnerError as exception:
        raise HTTPException(
            status_code=503,
            detail={"code": "IAC_EXECUTION_UNAVAILABLE", "message": str(exception)},
        ) from exception
    except (OSError, TypeError, ValueError) as exception:
        raise HTTPException(
            status_code=422,
            detail={"code": "IAC_APPLY_REQUEST_INVALID", "message": str(exception)},
        ) from exception


@app.post(
    "/v1/iac/destroy",
    response_model=IacApplyResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
@app.post("/governed/v1/iac/destroy", response_model=IacApplyResponse, dependencies=[Depends(require_token), Depends(require_execution_grant)])
def destroy_iac(request: IacDestroyApplyRequest) -> IacApplyResponse:
    """Apply exactly one encrypted, hash-verified saved destroy plan."""
    return apply_iac(request)


@app.post(
    "/v1/automation/validate",
    response_model=AutomationValidationResponse,
    dependencies=[Depends(require_token)],
)
def validate_automation(request: AutomationValidationRequest) -> AutomationValidationResponse:
    checks: list[dict] = []
    for step in request.steps:
        if step.type != "ansible":
            checks.append({"key": step.key, "status": "pass", "message": f"{step.type} configuration accepted."})
            continue
        try:
            message = validate_playbook(str(step.config.get("playbook", "")))
            checks.append({"key": step.key, "status": "pass", "message": message})
        except Exception as exception:
            checks.append({"key": step.key, "status": "fail", "message": str(exception)})
    return AutomationValidationResponse(ok=all(check["status"] == "pass" for check in checks), checks=checks)


@app.post(
    "/v1/automation/execute",
    response_model=AutomationRunResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
@app.post("/governed/v1/automation/execute", response_model=AutomationRunResponse, dependencies=[Depends(require_token), Depends(require_execution_grant)])
def execute_automation(request: AutomationRunRequest) -> AutomationRunResponse:
    if request.provider == "mock":
        artifacts = []
        for artifact_request in request.step.config.get("artifact_requests", []):
            if isinstance(artifact_request, dict) and artifact_request.get("kind") == "vm_facts":
                artifacts.append({
                    "kind": "vm_facts",
                    "schema_version": 1,
                    "display_name": artifact_request.get("display_name", "vm_stats.json"),
                    "content_type": "application/json",
                    "content": {
                        "hostname": "simulated-vm", "fqdn": "simulated-vm.local",
                        "operating_system": "Linux", "kernel": "simulated", "architecture": "x86_64",
                        "vcpus": 2, "memory_mb": 4096, "default_ipv4": {"address": request.host},
                        "all_ipv4_addresses": [request.host], "interfaces": ["eth0"], "mounts": [],
                        "virtualization_type": "mock", "virtualization_role": "guest",
                    },
                })
        declared_outputs = request.step.config.get("mock_declared_outputs", {})
        if not isinstance(declared_outputs, dict):
            declared_outputs = {}
        details: dict[str, Any] = {"artifacts": artifacts}
        if request.step.type == "health_check":
            expected_content = request.step.config.get("expected_content")
            details.update({
                "url": f"http://{request.host}:{int(request.step.config.get('port', 80))}{request.step.config.get('path', '/')}",
                "status": int(request.step.config.get("expected_status", 200)),
                "http_status": int(request.step.config.get("expected_status", 200)),
                "content_confirmed": expected_content is not None,
            })
        return AutomationRunResponse(
            changed=request.step.type == "ansible",
            output=f"Simulated {request.step.type} step.",
            declared_outputs=declared_outputs,
            details=details,
        )

    cancel_event = threading.Event()
    if request.job_id is not None:
        with _automation_cancel_lock:
            _automation_cancel_events[request.job_id] = cancel_event

    try:
        config = request.step.config
        if request.step.type == "guest_ready":
            target_exists = None
            if request.credentials and request.resource_group and request.vm_name:
                azure = AzureProvider(request)
                target_exists = lambda: azure.vm_exists(request.resource_group or "", request.vm_name or "")
                if not target_exists():
                    raise TargetMissingError("The Azure VM no longer exists; guest readiness cannot continue.")
            validate_automation_target(request.host, request.requires_ssh_key)
            details = wait_for_guest(
                request.host,
                int(config.get("port", 22)),
                request.step.timeout_seconds,
                cancelled=cancel_event.is_set,
                target_exists=target_exists,
            )
            return AutomationRunResponse(output="Guest connection is ready.", details=details)
        if request.step.type == "ansible":
            validate_automation_target(request.host, True)
            known_host_key = None
            if request.provider == "azure" and request.credentials and request.resource_group and request.vm_name:
                known_host_key = AzureProvider(request).ssh_host_public_key(request.resource_group, request.vm_name)
            result = run_playbook(
                request.host,
                request.remote_user,
                str(config.get("playbook", "")),
                dict(config.get("variables", {})),
                request.step.timeout_seconds,
                known_host_key=known_host_key,
                cancelled=cancel_event.is_set,
                private_key_path=automation_private_key_path(request.provider),
            )
            artifacts = []
            artifact_requests = config.get("artifact_requests", [])
            if not isinstance(artifact_requests, list) or len(artifact_requests) > 5:
                raise ValueError("Artifact requests must be an array of at most five controlled items.")
            for artifact_request in artifact_requests:
                if not isinstance(artifact_request, dict) or artifact_request.get("kind") != "vm_facts":
                    raise ValueError("The automation step requested an unsupported artifact kind.")
                display_name = artifact_request.get("display_name", "vm_stats.json")
                if not isinstance(display_name, str) or re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9_-]{0,119}\.json", display_name) is None:
                    raise ValueError("The VM facts artifact filename is invalid.")
                artifacts.append({
                    "kind": "vm_facts",
                    "schema_version": 1,
                    "display_name": display_name,
                    "content_type": "application/json",
                    "content": collect_vm_facts(
                        request.host,
                        request.remote_user,
                        min(request.step.timeout_seconds, 120),
                        known_host_key=known_host_key,
                        cancelled=cancel_event.is_set,
                        private_key_path=automation_private_key_path(request.provider),
                    ),
                })
            return AutomationRunResponse(
                changed=result["changed"], output=result["output"],
                declared_outputs=result["declared_outputs"], details={"artifacts": artifacts}
            )
        if request.step.type == "health_check":
            validate_automation_target(request.host, False)
            details = check_http(
                request.host,
                str(config.get("path", "/")),
                int(config.get("port", 80)),
                int(config.get("expected_status", 200)),
                request.step.timeout_seconds,
                expected_content=config.get("expected_content"),
                cancelled=cancel_event.is_set,
            )
            return AutomationRunResponse(output="Health check passed.", details=details)
    except Exception as exception:
        code = {
            AutomationCancelledError: "AutomationCancelled",
            AutomationConnectivityError: "AutomationConnectivityUnavailable",
            TargetMissingError: "AzureVmMissing",
        }.get(type(exception), "AutomationStepFailed")
        raise HTTPException(status_code=422, detail={"code": code, "message": str(exception)}) from exception
    finally:
        if request.job_id is not None:
            with _automation_cancel_lock:
                if _automation_cancel_events.get(request.job_id) is cancel_event:
                    _automation_cancel_events.pop(request.job_id, None)

    raise HTTPException(status_code=422, detail={"code": "UnsupportedAutomationStep", "message": request.step.type})


@app.get(
    "/v1/automation/ssh-key",
    response_model=AutomationSshKeyStatus,
    dependencies=[Depends(require_token)],
)
def ssh_key_status() -> AutomationSshKeyStatus:
    return AutomationSshKeyStatus(**automation_ssh_key_status())


@app.post(
    "/v1/automation/ssh-key",
    response_model=AutomationSshKeyStatus,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
def provision_ssh_key() -> AutomationSshKeyStatus:
    try:
        return AutomationSshKeyStatus(**ensure_automation_ssh_key())
    except (OSError, subprocess.SubprocessError, ValueError) as exception:
        raise HTTPException(status_code=422, detail=str(exception)) from exception

@app.post("/v1/automation/jobs/{job_id}/cancel", dependencies=[Depends(require_token), Depends(require_execution_grant)])
def cancel_automation(job_id: int) -> dict[str, bool]:
    with _automation_cancel_lock:
        event = _automation_cancel_events.get(job_id)
        if event:
            event.set()
    return {"cancelled": event is not None}


def provider_failure(
    exception: Exception,
    provider: str = "azure",
    resources: list[dict] | None = None,
) -> HTTPException:
    return HTTPException(status_code=502, detail=provider_error(exception, provider, resources))


@app.post("/v1/jobs/execute", response_model=JobResponse, dependencies=[Depends(require_token), Depends(require_execution_grant)])
@app.post("/governed/v1/jobs/execute", response_model=JobResponse, dependencies=[Depends(require_token), Depends(require_execution_grant)])
def execute(job: JobRequest) -> JobResponse:
    # Idempotency: if the caller supplies a key and we have a cached result,
    # return it immediately without re-executing the provider operation.
    if job.idempotency_key:
        cached = _idempotency_get(job.idempotency_key)
        if cached is not None:
            return cached

    provider = None
    try:
        if job.provider == "mock":
            provider = MockProvider()
        elif job.provider == "aws":
            from intelliconops_worker.providers.aws import AwsProvider
            provider = AwsProvider(job)
        elif job.provider == "gcp":
            from intelliconops_worker.providers.gcp import GcpProvider
            provider = GcpProvider(job)
        else:
            provider = AzureProvider(job)
        result = provider.execute(job)
        target_ip = result.get("public_ip") or result.get("private_ip")
        if job.action == "create" and job.vm.run_ansible:
            if job.provider == "mock":
                result["ansible"] = "simulated"
            elif target_ip:
                run_baseline(target_ip)
                result["ansible"] = "completed"
    except Exception as exception:
        resources = getattr(getattr(provider, "resource_ledger", None), "snapshot", lambda: [])()
        raise provider_failure(exception, job.provider, resources) from exception

    resources = getattr(getattr(provider, "resource_ledger", None), "snapshot", lambda: [])()
    response = JobResponse(job_id=job.job_id, result=result, resources=resources)

    # Cache the successful response so that retried deliveries of the same
    # logical job are answered from cache rather than re-executed.
    if job.idempotency_key:
        _idempotency_set(job.idempotency_key, response)

    return response


@app.post(
    "/v1/vms/run-command",
    response_model=RemoteCommandResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
def run_command(request: RemoteCommandRequest) -> RemoteCommandResponse:
    try:
        output = AzureProvider(request).run_command(
            request.resource_group,
            request.vm_name,
            request.command,
        )
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception) from exception

    return RemoteCommandResponse(output=output)


@app.post(
    "/v1/capabilities/vm-sizes",
    response_model=VmSizeCatalogResponse,
    dependencies=[Depends(require_token)],
)
def vm_sizes(request: VmSizeCatalogRequest) -> VmSizeCatalogResponse:
    try:
        if request.provider == 'aws':
            from intelliconops_worker.providers.aws import _list_aws_instance_types
            sizes = _list_aws_instance_types(request.location, request.credentials)
        elif request.provider == 'gcp':
            from intelliconops_worker.providers.gcp import GcpProvider
            sizes = GcpProvider(request).vm_sizes(request.location, request.zone)
        else:
            sizes = AzureProvider(request).vm_sizes(request.location, request.zone)
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception) from exception
    except Exception as exception:
        raise provider_failure(exception, request.provider) from exception

    return VmSizeCatalogResponse(location=request.location, zone=request.zone, sizes=sizes)


@app.post(
    "/v1/capabilities/preflight",
    response_model=PreflightResponse,
    dependencies=[Depends(require_token)],
)
def preflight(request: PreflightRequest) -> PreflightResponse:
    try:
        if request.provider == 'aws':
            from intelliconops_worker.providers.aws import _aws_preflight
            checks = _aws_preflight(request)
        elif request.provider == 'gcp':
            from intelliconops_worker.providers.gcp import GcpProvider
            checks = GcpProvider(request).preflight(request)
        else:
            checks = AzureProvider(request).preflight(request)
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception, request.provider) from exception
    except Exception as exception:
        raise provider_failure(exception, request.provider) from exception

    return PreflightResponse(
        ok=not any(check["status"] == "fail" for check in checks),
        checks=checks,
    )


@app.post(
    "/v1/capabilities/discover",
    response_model=DiscoveryResponse,
    dependencies=[Depends(require_token)],
)
def discover(request: DiscoveryRequest) -> DiscoveryResponse:
    try:
        if request.provider == 'aws':
            from intelliconops_worker.providers.aws import _discover_aws
            result = _discover_aws(request.region or 'eu-west-2', request.credentials)
        elif request.provider == 'gcp':
            from intelliconops_worker.providers.gcp import GcpProvider
            result = GcpProvider(request).discover()
        else:
            result = AzureProvider(request).discover()
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception) from exception
    except Exception as exception:
        raise HTTPException(status_code=502, detail={
            'code': 'discover_failed',
            'message': str(exception),
        }) from exception

    return DiscoveryResponse(
        ok=result.get("ok", False),
        resources=result.get("resources", []),
        resource_groups_scanned=result.get("resource_groups_scanned", 0),
        total_discovered=result.get("total_discovered", 0),
        error=result.get("error"),
    )


@app.post(
    "/v1/capabilities/detect-drift",
    response_model=DriftDetectResponse,
    dependencies=[Depends(require_token)],
)
def detect_drift(request: DriftDetectRequest) -> DriftDetectResponse:
    try:
        if request.provider == 'aws':
            result = _detect_aws_drift(request)
        else:
            result = AzureProvider(request).detect_drift(request)
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception) from exception

    return DriftDetectResponse(**result)


@app.post(
    "/v1/capabilities/detect-orphans",
    response_model=OrphanDetectResponse,
    dependencies=[Depends(require_token)],
)
def detect_orphans(request: OrphanDetectRequest) -> OrphanDetectResponse:
    try:
        result = AzureProvider(request).detect_orphans()
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception) from exception

    return OrphanDetectResponse(**result)


@app.post(
    "/v1/capabilities/cleanup-orphan",
    response_model=OrphanCleanupResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
def cleanup_orphan(request: OrphanCleanupRequest) -> OrphanCleanupResponse:
    try:
        result = AzureProvider(request).cleanup_orphan(request)
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception) from exception

    return OrphanCleanupResponse(**result)


@app.post(
    "/v1/capabilities/subnets",
    response_model=SubnetListResponse,
    dependencies=[Depends(require_token)],
)
def list_subnets(request: SubnetListRequest) -> SubnetListResponse:
    try:
        if request.provider == 'aws':
            result = _list_aws_subnets(request)
        elif request.provider == 'gcp':
            result = _list_gcp_subnets(request)
        else:
            result = AzureProvider(request).list_subnets(request.region)
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception) from exception
    except Exception as exception:
        raise provider_failure(exception, request.provider) from exception

    return SubnetListResponse(**result)


def _detect_aws_drift(request: DriftDetectRequest) -> dict:
    """Compare the desired state against the live EC2 instance."""
    import subprocess, json as _json
    region = request.resource_group  # resource_group carries the subnet ID for AWS, not the region
    profile = 'intelliconops'

    # Use the instance's external_id to fetch live state
    instance_id = request.external_id
    cmd = [
        'aws', 'ec2', 'describe-instances',
        '--region', 'eu-west-2',
        '--instance-ids', instance_id,
        '--query', 'Reservations[0].Instances[0].{State:State.Name,Type:InstanceType,Priv:PrivateIpAddress,Pub:PublicIpAddress}',
        '--output', 'json',
        '--profile', profile,
    ]
    r = subprocess.run(cmd, capture_output=True, text=True, timeout=30)
    if r.returncode != 0:
        return {
            'ok': False,
            'external_id': instance_id,
            'vm_name': request.vm_name,
            'drift_status': 'unknown',
            'observed_state': {},
            'drifted_fields': [],
            'error': r.stderr.strip(),
        }

    try:
        live = _json.loads(r.stdout)
    except Exception:
        return {
            'ok': True,
            'external_id': instance_id,
            'vm_name': request.vm_name,
            'drift_status': 'unknown',
            'observed_state': {},
            'drifted_fields': [],
            'error': 'Could not parse EC2 response.',
        }

    observed = {
        'status': live.get('State', 'unknown'),
        'size': live.get('Type', ''),
        'private_ip': live.get('Priv') or None,
        'public_ip': live.get('Pub') or None,
    }
    desired = request.desired_state or {}

    drifted_fields: list[dict[str, Any]] = []
    for field, label in [('status', 'Power state'), ('size', 'Instance type'), ('private_ip', 'Private IP')]:
        desired_val = desired.get(field)
        observed_val = observed.get(field)
        if desired_val is not None and observed_val is not None and desired_val != observed_val:
            drifted_fields.append({
                'field': field,
                'label': label,
                'desired': desired_val,
                'observed': observed_val,
                'drifted': True,
            })

    drift_status = 'drifted' if drifted_fields else 'in_sync'

    return {
        'ok': True,
        'external_id': instance_id,
        'vm_name': request.vm_name,
        'drift_status': drift_status,
        'observed_state': observed,
        'drifted_fields': drifted_fields,
        'error': None,
    }


def _list_aws_subnets(request: SubnetListRequest) -> dict:
    from intelliconops_worker.providers.aws import aws_account_environment

    with aws_account_environment(request.credentials) as env:
        return _list_aws_subnets_with_environment(request, env)


def _list_aws_subnets_with_environment(request: SubnetListRequest, env: dict[str, str]) -> dict:
    """List AWS subnets tagged by IntelliconOps in the target region."""
    import subprocess, json as _json
    region = request.region or 'eu-west-2'
    profile = 'intelliconops'

    cmd = [
        'aws', 'ec2', 'describe-subnets',
        '--region', region,
        '--filters', 'Name=tag:ManagedBy,Values=IntelliconOps',
        '--query', 'Subnets[*].{id:SubnetId,name:Tags[?Key==`Name`]|[0].Value,cidr:CidrBlock,az:AvailabilityZone,vpc:VpcId}',
        '--output', 'json',
        '--profile', profile,
    ]
    result = subprocess.run(cmd, capture_output=True, text=True, timeout=30, env=env)
    if result.returncode != 0:
        return {'ok': False, 'subnets': [], 'error': result.stderr.strip()}

    raw = _json.loads(result.stdout)
    # Also get VPC names for display
    vpc_cmd = [
        'aws', 'ec2', 'describe-vpcs',
        '--region', region,
        '--filters', 'Name=tag:ManagedBy,Values=IntelliconOps',
        '--query', 'Vpcs[*].{id:VpcId,name:Tags[?Key==`Name`].Value|[0]}',
        '--output', 'json',
        '--profile', profile,
    ]
    vpc_result = subprocess.run(vpc_cmd, capture_output=True, text=True, timeout=15, env=env)
    if vpc_result.returncode != 0:
        return {'ok': False, 'subnets': [], 'error': vpc_result.stderr.strip() or 'VPC lookup failed.'}
    vpc_names = {}
    if vpc_result.returncode == 0:
        for v in _json.loads(vpc_result.stdout):
            vpc_names[v['id']] = v.get('name', v['id'])

    subnets = []
    for s in raw:
        tag_name = s.get('name') or s['id']
        vpc_name = vpc_names.get(s['vpc'], s['vpc'])
        subnets.append({
            'id': s['id'],
            'name': tag_name,
            'vnet_name': f"{vpc_name}",
            'resource_group': s['az'],
            'address_prefix': s.get('cidr', ''),
        })

    return {'ok': True, 'subnets': subnets, 'error': None}


@app.post(
    "/v1/capabilities/security-groups",
    response_model=SecurityGroupListResponse,
    dependencies=[Depends(require_token)],
)
def list_security_groups(request: SecurityGroupListRequest) -> SecurityGroupListResponse:
    try:
        result = _list_aws_security_groups(request)
    except Exception as exception:
        raise provider_failure(exception, request.provider) from exception

    return SecurityGroupListResponse(**result)


def _list_aws_security_groups(request: SecurityGroupListRequest) -> dict:
    from intelliconops_worker.providers.aws import aws_account_environment

    with aws_account_environment(request.credentials) as env:
        return _list_aws_security_groups_with_environment(request, env)


def _list_aws_security_groups_with_environment(request: SecurityGroupListRequest, env: dict[str, str]) -> dict:
    """List security groups that live in IntelliconOps-managed VPCs for the region.

    Scoping to VPCs that contain IntelliconOps-managed subnets keeps unrelated
    VPCs (e.g. the account default VPC) out of the selectable choices.
    """
    import subprocess, json as _json
    region = request.region or 'eu-west-2'
    profile = 'intelliconops'

    subnet_cmd = [
        'aws', 'ec2', 'describe-subnets',
        '--region', region,
        '--filters', 'Name=tag:ManagedBy,Values=IntelliconOps',
        '--query', 'Subnets[*].VpcId',
        '--output', 'json',
        '--profile', profile,
    ]
    subnet_result = subprocess.run(subnet_cmd, capture_output=True, text=True, timeout=30, env=env)
    if subnet_result.returncode != 0:
        return {'ok': False, 'security_groups': [], 'error': subnet_result.stderr.strip()}

    vpc_ids = sorted({vpc for vpc in _json.loads(subnet_result.stdout or '[]') if vpc})
    if not vpc_ids:
        return {'ok': True, 'security_groups': [], 'error': None}

    sg_cmd = [
        'aws', 'ec2', 'describe-security-groups',
        '--region', region,
        '--filters', 'Name=vpc-id,Values=' + ','.join(vpc_ids),
        '--query', 'SecurityGroups[*].{id:GroupId,name:GroupName,description:Description,vpc_id:VpcId}',
        '--output', 'json',
        '--profile', profile,
    ]
    sg_result = subprocess.run(sg_cmd, capture_output=True, text=True, timeout=30, env=env)
    if sg_result.returncode != 0:
        return {'ok': False, 'security_groups': [], 'error': sg_result.stderr.strip()}

    groups = []
    for g in _json.loads(sg_result.stdout or '[]'):
        gid = g.get('id', '')
        if not gid:
            continue
        groups.append({
            'id': gid,
            'name': g.get('name', '') or gid,
            'description': g.get('description', '') or '',
            'vpc_id': g.get('vpc_id', '') or '',
        })

    return {'ok': True, 'security_groups': groups, 'error': None}


def _list_gcp_subnets(request: SubnetListRequest) -> dict:
    """List GCP VPC subnets in the target region using gcloud CLI."""
    import os
    import shutil
    import tempfile
    import subprocess
    import json as _json

    project_id = request.credentials.gcp_project_id or ""
    if not project_id:
        return {'ok': False, 'subnets': [], 'error': 'gcp_project_id is required'}

    region = request.region or 'europe-west2'
    key_file = None
    config_dir = None

    key_content = request.credentials.gcp_service_account_key
    if key_content:
        tf = tempfile.NamedTemporaryFile(mode='w', suffix='.json', delete=False, prefix='gcpkey_')
        tf.write(key_content)
        tf.flush()
        tf.close()
        key_file = tf.name

        config_dir = tempfile.mkdtemp(prefix='gcloud_cfg_')
        env = {**os.environ, 'CLOUDSDK_CONFIG': config_dir}
        activate = subprocess.run(
            ['gcloud', 'auth', 'activate-service-account', f'--key-file={key_file}'],
            capture_output=True, text=True, timeout=30, env=env,
        )
        if activate.returncode != 0:
            return {'ok': False, 'subnets': [], 'error': f"Auth failed: {activate.stderr.strip()}"}
    else:
        env = os.environ.copy()

    try:
        cmd = [
            'gcloud', '--project', project_id, '--format', 'json',
            'compute', 'networks', 'subnets', 'list',
            f'--regions={region}',
        ]
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=30, env=env)
        if result.returncode != 0:
            return {'ok': False, 'subnets': [], 'error': result.stderr.strip()}

        raw = _json.loads(result.stdout) if result.stdout.strip() else []
        subnets = []
        for s in raw:
            subnet_name = s.get('name', '')
            network_url = s.get('network', '')
            network_name = network_url.split('/')[-1] if '/' in network_url else network_url
            subnets.append({
                'id': s.get('selfLink', subnet_name),
                'name': subnet_name,
                'vnet_name': network_name,
                'resource_group': project_id,
                'address_prefix': s.get('ipCidrRange', ''),
            })
        return {'ok': True, 'subnets': subnets, 'error': None}
    finally:
        if key_file and os.path.exists(key_file):
            try:
                os.unlink(key_file)
            except OSError:
                pass
        if config_dir and os.path.exists(config_dir):
            shutil.rmtree(config_dir, ignore_errors=True)


@app.post(
    "/v1/capabilities/estimate-price",
    response_model=EstimatePriceResponse,
    dependencies=[Depends(require_token)],
)
def estimate_price(request: EstimatePriceRequest) -> EstimatePriceResponse:
    try:
        result = AzureProvider(request).estimate_price(request)
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception) from exception

    return EstimatePriceResponse(**result)


@app.post(
    "/v1/capabilities/cost-export",
    response_model=CostExportResponse,
    dependencies=[Depends(require_token)],
)
def cost_export(request: CostExportRequest) -> CostExportResponse:
    try:
        result = AzureProvider(request).fetch_costs(request)
    except (AzureError, ValueError) as exception:
        raise provider_failure(exception) from exception

    return CostExportResponse(**result)


@app.post(
    "/v1/cli/execute",
    response_model=CliExecuteResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
def execute_cli(request: CliExecuteRequest) -> CliExecuteResponse:
    """Execute a CLI command for the given cloud provider.

    - Azure: authenticates with service principal credentials, then runs the command.
    - AWS: runs the command directly (authentication handled by the --profile flag in the command).
    """
    # ── AWS path: isolated IAM Roles Anywhere profile per request ──
    if request.provider == 'aws':
        if not request.aws_role_arn or not request.aws_trust_anchor_arn or not request.aws_profile_arn:
            return CliExecuteResponse(
                success=False, exit_code=-1, stdout="", stderr=None,
                error="AWS role, trust-anchor, and Roles Anywhere profile ARNs are required.",
            )

        certificate = Path(os.getenv("AWS_ROLES_ANYWHERE_CERTIFICATE", "/workspace/aws/worker.pem"))
        private_key = Path(os.getenv("AWS_ROLES_ANYWHERE_PRIVATE_KEY", "/workspace/aws/worker.key"))
        signing_helper = Path(os.getenv("AWS_SIGNING_HELPER", "/usr/local/bin/aws_signing_helper"))
        missing = [str(path) for path in (certificate, private_key, signing_helper) if not path.is_file()]
        if missing:
            return CliExecuteResponse(
                success=False, exit_code=-1, stdout="", stderr=None,
                error="AWS Roles Anywhere material is unavailable in the worker: "+", ".join(missing),
            )

        aws_config_dir = tempfile.mkdtemp(prefix="awscfg_")
        aws_config = Path(aws_config_dir) / "config"
        aws_config.write_text(
            "[profile intelliconops]\n"
            "credential_process = "
            f"{signing_helper} credential-process "
            f"--certificate {certificate} "
            f"--private-key {private_key} "
            f"--trust-anchor-arn {request.aws_trust_anchor_arn} "
            f"--profile-arn {request.aws_profile_arn} "
            f"--role-arn {request.aws_role_arn}\n",
            encoding="utf-8",
        )
        aws_config.chmod(0o600)
        env = {
            **os.environ,
            "AWS_CONFIG_FILE": str(aws_config),
            "AWS_SHARED_CREDENTIALS_FILE": "/dev/null",
            "AWS_PAGER": "",
        }
        logger.info("Executing AWS CLI command: %s", request.command)
        try:
            result = subprocess.run(
                request.command,
                shell=True,
                capture_output=True,
                text=True,
                timeout=request.timeout_seconds,
                env=env,
            )
            return CliExecuteResponse(
                success=result.returncode == 0,
                exit_code=result.returncode,
                stdout=result.stdout or "(no output)",
                stderr=result.stderr or None,
            )
        except subprocess.TimeoutExpired:
            return CliExecuteResponse(
                success=False,
                exit_code=-1,
                stdout="",
                stderr=None,
                error=f"Command timed out after {request.timeout_seconds}s.",
            )
        except Exception as exc:
            return CliExecuteResponse(
                success=False,
                exit_code=-1,
                stdout="",
                stderr=None,
                error=str(exc),
            )
        finally:
            shutil.rmtree(aws_config_dir, ignore_errors=True)

    # ── GCP path: activate service account, then run ──
    if request.provider == 'gcp':
        if not request.gcp_project_id or not request.gcp_service_account_key:
            return CliExecuteResponse(
                success=False, exit_code=-1, stdout="", stderr=None,
                error="gcp_project_id and gcp_service_account_key are required for GCP CLI authentication.",
            )

        key_file = None
        config_dir = None
        try:
            key_handle = tempfile.NamedTemporaryFile(mode='w', suffix='.json', delete=False, prefix='gcpkey_')
            key_handle.write(request.gcp_service_account_key)
            key_handle.flush()
            key_handle.close()
            key_file = key_handle.name

            config_dir = tempfile.mkdtemp(prefix='gcloud_cfg_')
            env = {**os.environ, 'CLOUDSDK_CONFIG': config_dir}

            activate = subprocess.run(
                ['gcloud', 'auth', 'activate-service-account', f'--key-file={key_file}'],
                capture_output=True, text=True, timeout=30, env=env,
            )
            if activate.returncode != 0:
                return CliExecuteResponse(
                    success=False, exit_code=-1, stdout="", stderr=activate.stderr,
                    error=f"GCP auth failed: {activate.stderr.strip()}",
                )

            # Set project
            subprocess.run(
                ['gcloud', 'config', 'set', 'project', request.gcp_project_id],
                capture_output=True, text=True, timeout=10, env=env,
            )

            logger.info("Executing GCP CLI command: %s", request.command)
            result = subprocess.run(
                request.command,
                shell=True,
                capture_output=True,
                text=True,
                timeout=request.timeout_seconds,
                env=env,
            )
            return CliExecuteResponse(
                success=result.returncode == 0,
                exit_code=result.returncode,
                stdout=result.stdout or "(no output)",
                stderr=result.stderr or None,
            )
        except subprocess.TimeoutExpired:
            return CliExecuteResponse(
                success=False, exit_code=-1, stdout="", stderr=None,
                error=f"Command timed out after {request.timeout_seconds}s.",
            )
        except Exception as exc:
            return CliExecuteResponse(
                success=False, exit_code=-1, stdout="", stderr=None, error=str(exc),
            )
        finally:
            if key_file and os.path.exists(key_file):
                try: os.unlink(key_file)
                except OSError: pass
            if config_dir and os.path.exists(config_dir):
                shutil.rmtree(config_dir, ignore_errors=True)

    # ── Azure path: authenticate first, then run ──
    if not request.tenant_id or not request.client_id or not request.client_secret:
        return CliExecuteResponse(
            success=False,
            exit_code=-1,
            stdout="",
            stderr=None,
            error="Tenant ID, client ID and client secret are all required for CLI authentication.",
        )

    # Isolate CLI state per request
    azure_config_dir = tempfile.mkdtemp(prefix="azcfg_")
    env = os.environ.copy()
    env["AZURE_CONFIG_DIR"] = azure_config_dir

    try:
        # ── Step 1: authenticate ──────────────────────────────────
        login_cmd = (
            f"az login --service-principal "
            f"-u {request.client_id} "
            f"-p {request.client_secret} "
            f"--tenant {request.tenant_id} "
            f"--output none "
            f"--allow-no-subscriptions"
        )

        logger.info("Authenticating Azure CLI service principal")

        login_result = subprocess.run(
            login_cmd,
            shell=True,
            capture_output=True,
            text=True,
            timeout=30,
            env=env,
        )

        if login_result.returncode != 0:
            return CliExecuteResponse(
                success=False,
                exit_code=login_result.returncode,
                stdout="",
                stderr=login_result.stderr or None,
                error=f"az login failed: {login_result.stderr.strip()}",
            )

        # ── Step 2: set subscription (optional) ───────────────────
        if request.subscription_id:
            sub_cmd = f"az account set --subscription {request.subscription_id} --output none"
            sub_result = subprocess.run(
                sub_cmd,
                shell=True,
                capture_output=True,
                text=True,
                timeout=30,
                env=env,
            )
            if sub_result.returncode != 0:
                return CliExecuteResponse(
                    success=False,
                    exit_code=sub_result.returncode,
                    stdout="",
                    stderr=sub_result.stderr or None,
                    error=f"az account set failed: {sub_result.stderr.strip()}",
                )

        # ── Step 3: run the requested command ─────────────────────
        logger.info("Executing CLI command: %s", request.command)

        result = subprocess.run(
            request.command,
            shell=True,
            capture_output=True,
            text=True,
            timeout=request.timeout_seconds,
            env=env,
        )

        return CliExecuteResponse(
            success=result.returncode == 0,
            exit_code=result.returncode,
            stdout=result.stdout or "(no output)",
            stderr=result.stderr or None,
        )

    except subprocess.TimeoutExpired:
        return CliExecuteResponse(
            success=False,
            exit_code=-1,
            stdout="",
            stderr=None,
            error=f"Command timed out after {request.timeout_seconds}s.",
        )
    except Exception as exc:
        return CliExecuteResponse(
            success=False,
            exit_code=-1,
            stdout="",
            stderr=None,
            error=str(exc),
        )
    finally:
        # Clean up the isolated config directory
        try:
            shutil.rmtree(azure_config_dir, ignore_errors=True)
        except Exception:
            pass


# ── WireGuard tunnel management ────────────────────────────────────────────


@app.post(
    "/v1/wireguard/up",
    response_model=WireGuardResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
def wireguard_up(request: WireGuardUpRequest) -> WireGuardResponse:
    """Apply a WireGuard client config inside the worker and bring the tunnel up.

    This lets the worker reach cloud workload VMs on their private IPs without
    any manual host configuration. Requires the container to run with NET_ADMIN
    and /dev/net/tun (see docker-compose).
    """
    iface = request.interface
    if "[Interface]" not in request.config:
        return WireGuardResponse(
            success=False, exit_code=-1,
            error="Config does not look like a WireGuard config (no [Interface] section).",
        )

    conf_path = f"/etc/wireguard/{iface}.conf"
    try:
        os.makedirs("/etc/wireguard", mode=0o700, exist_ok=True)
        with open(conf_path, "w") as handle:
            handle.write(normalize_client_config(request.config))
        os.chmod(conf_path, 0o600)
    except OSError as exc:
        return WireGuardResponse(success=False, exit_code=-1, error=f"Could not write config: {exc}")

    # Bring the target interface down (if already up), then up.
    subprocess.run(
        f"wg-quick down {iface}", shell=True, capture_output=True, text=True, timeout=30,
    )
    up = subprocess.run(
        f"wg-quick up {iface}", shell=True, capture_output=True, text=True, timeout=30,
    )
    if up.returncode != 0:
        return WireGuardResponse(
            success=False, exit_code=up.returncode, stdout=up.stdout or "",
            stderr=up.stderr or None,
            error="wg-quick up failed. Ensure the worker has NET_ADMIN and /dev/net/tun.",
        )

    show = subprocess.run("wg show", shell=True, capture_output=True, text=True, timeout=15)
    return WireGuardResponse(
        success=True, exit_code=0,
        stdout=(show.stdout or "").strip() or "Tunnel is up.",
        stderr=None,
    )


@app.get(
    "/v1/wireguard/status",
    response_model=WireGuardResponse,
    dependencies=[Depends(require_token)],
)
def wireguard_status() -> WireGuardResponse:
    show = subprocess.run("wg show", shell=True, capture_output=True, text=True, timeout=15)
    up = show.returncode == 0 and bool((show.stdout or "").strip())
    return WireGuardResponse(
        success=up, exit_code=show.returncode,
        stdout=(show.stdout or "").strip() or "No active WireGuard interface.",
        stderr=show.stderr or None,
    )


@app.post(
    "/v1/wireguard/down",
    response_model=WireGuardResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
def wireguard_down(
    interface: str = Query(default="wg0", pattern=r"^[a-zA-Z0-9_-]{1,15}$"),
    remove_config: bool = Query(default=False),
) -> WireGuardResponse:
    down = subprocess.run(
        ["wg-quick", "down", interface], capture_output=True, text=True, timeout=30,
    )
    config_path = Path(f"/etc/wireguard/{interface}.conf")
    if remove_config:
        config_path.unlink(missing_ok=True)
    return WireGuardResponse(
        success=down.returncode == 0 or remove_config, exit_code=down.returncode,
        stdout=(down.stdout or "").strip() or f"Tunnel {interface} is down.",
        stderr=down.stderr or None,
    )


# ── Workload NAT (router as NAT gateway for private workload VMs) ──────────

# Module-level cache for NAT state so we don't SSH into the router on every
# status poll.  TTL is generous because the iptables rules are persistent
# until someone manually toggles the feature.
_nat_state_cache: dict[str, tuple[float, bool]] = {}

SSH_KEY_PATH = os.getenv("ANSIBLE_PRIVATE_KEY_FILE", "/workspace/ssh/automation_ed25519")


def _nat_cache_key(router_ip: str, workload_subnet: str) -> str:
    return f"{router_ip}:{workload_subnet}"


def _ssh_router(router_ip: str, user: str, script: str, timeout: int = 30, key_path: str | None = None) -> subprocess.CompletedProcess:
    """Run a shell script on the WireGuard router via SSH."""
    ssh_key = key_path or SSH_KEY_PATH
    return subprocess.run(
        [
            "ssh",
            "-i", ssh_key,
            "-o", "StrictHostKeyChecking=accept-new",
            "-o", "ConnectTimeout=10",
            "-o", "BatchMode=yes",
            f"{user}@{router_ip}",
            "sudo", "bash", "-c", shlex.quote(script),
        ],
        capture_output=True, text=True, timeout=timeout,
    )


def _check_nat_iptables(router_ip: str, user: str, workload_subnet: str, key_path: str | None = None) -> bool:
    """Check if MASQUERADE rule exists for the workload subnet on the router."""
    result = _ssh_router(
        router_ip, user,
        "UPLINK=$(ip -o -4 route show default | awk '{print $5; exit}'); "
        f"test -n \"$UPLINK\" && iptables -t nat -C POSTROUTING -s {workload_subnet} -o \"$UPLINK\" -j MASQUERADE 2>&1 "
        "&& echo NAT_ACTIVE || echo NAT_INACTIVE",
        key_path=key_path,
    )
    return "NAT_ACTIVE" in (result.stdout or "")


def _apply_azure_nat_route(enabled: bool, config: dict) -> tuple[bool, str]:
    """Add or remove a User-Defined Route for 0.0.0.0/0 → router in Azure."""
    rg = config.get("vnet_resource_group", "NetworkWatcherRG")
    rt_name = config.get("route_table_name", "intelliconops-workload-rt")
    vnet = config.get("vnet_name", "intelliconops-network1")
    router_ip = config.get("router_private_ip", "10.0.0.100")
    location = config.get("location", "uksouth")

    try:
        if enabled:
            # Create route table if not exists
            subprocess.run(
                f"az network route-table create -g {rg} -n {rt_name} --location {location} -o none",
                shell=True, capture_output=True, text=True, timeout=30,
            )
            # Add default route pointing to router
            subprocess.run(
                f"az network route-table route create -g {rg} --route-table-name {rt_name} "
                f"-n default-to-router --address-prefix 0.0.0.0/0 "
                f"--next-hop-type VirtualAppliance --next-hop-ip-address {router_ip} -o none",
                shell=True, capture_output=True, text=True, timeout=30,
            )
            # Associate with workload subnet
            subprocess.run(
                f"az network vnet subnet update -g {rg} --vnet-name {vnet} -n default "
                f"--route-table {rt_name} -o none",
                shell=True, capture_output=True, text=True, timeout=30,
            )
            return True, f"UDR route 0.0.0.0/0 → {router_ip} added to Azure route table {rt_name}."
        else:
            # Disassociate route table from subnet
            subprocess.run(
                f"az network vnet subnet update -g {rg} --vnet-name {vnet} -n default "
                f"--route-table '' -o none",
                shell=True, capture_output=True, text=True, timeout=30,
            )
            # Remove the route
            subprocess.run(
                f"az network route-table route delete -g {rg} --route-table-name {rt_name} "
                f"-n default-to-router -o none",
                shell=True, capture_output=True, text=True, timeout=30,
            )
            return True, f"UDR route removed from Azure subnet."
    except Exception as exc:
        return False, f"Azure route update failed: {exc}"


def _apply_aws_nat_route(enabled: bool, config: dict, credentials, workload_subnet: str) -> tuple[bool, str]:
    """Add or remove the private-subnet default route and the router security-group
    rule that admits forwarded workload traffic, using isolated account credentials."""
    from intelliconops_worker.providers.aws import aws_account_environment

    region = config.get("aws_region", "eu-west-2")
    vpc_filter = [f"Name=vpc-id,Values={config['aws_vpc_id']}"] if config.get("aws_vpc_id") else []
    router_name = config.get("router_instance_name", "intelliconops-wg-router")
    router_sg_name = config.get("router_security_group_name", "intelliconops-wg-sg")

    def aws(env: dict[str, str], *args: str) -> subprocess.CompletedProcess:
        return subprocess.run(
            ["aws", "--region", region, "--profile", "intelliconops", "--no-cli-pager", *args],
            capture_output=True, text=True, timeout=30, env=env,
        )

    def failure(operation: str, result: subprocess.CompletedProcess) -> tuple[bool, str]:
        detail = (result.stderr or result.stdout or f"exit code {result.returncode}").strip()
        return False, f"AWS {operation} failed: {detail}"

    def lookup(env: dict[str, str], operation: str, *args: str) -> tuple[str, tuple[bool, str] | None]:
        result = aws(env, "ec2", *args, "--output", "text")
        if result.returncode != 0:
            return "", failure(operation, result)
        value = (result.stdout or "").strip()
        return ("" if value == "None" else value), None

    # Security groups also filter traffic the router forwards, so the router's
    # group must admit the workload subnet or NAT'd traffic is dropped at its ENI.
    def forwarding_rule(description: str | None = None) -> str:
        cidr = {"CidrIp": workload_subnet}
        if description:
            cidr["Description"] = description
        return json.dumps([{"IpProtocol": "-1", "IpRanges": [cidr]}])

    try:
        with aws_account_environment(credentials) as env:
            rt_id, error = lookup(
                env, "private route-table lookup", "describe-route-tables",
                "--filters", "Name=tag:Name,Values=intelliconops-private-rt", *vpc_filter,
                "--query", "RouteTables[0].RouteTableId",
            )
            if error:
                return error
            sg_id, error = lookup(
                env, "router security-group lookup", "describe-security-groups",
                "--filters", f"Name=group-name,Values={router_sg_name}",
                "Name=tag:ManagedBy,Values=IntelliconOps", *vpc_filter,
                "--query", "SecurityGroups[0].GroupId",
            )
            if error:
                return error

            if not enabled:
                removed = []
                if rt_id:
                    deleted = aws(
                        env, "ec2", "delete-route", "--route-table-id", rt_id,
                        "--destination-cidr-block", "0.0.0.0/0",
                    )
                    if deleted.returncode != 0 and "InvalidRoute.NotFound" not in (deleted.stderr or ""):
                        return failure("default route removal", deleted)
                    removed.append(f"default route removed from {rt_id}")
                if sg_id:
                    revoked = aws(
                        env, "ec2", "revoke-security-group-ingress", "--group-id", sg_id,
                        "--ip-permissions", forwarding_rule(),
                    )
                    if revoked.returncode != 0 and "InvalidPermission.NotFound" not in (revoked.stderr or ""):
                        return failure("router security-group rule removal", revoked)
                    removed.append(f"{workload_subnet} forwarding rule removed from {sg_id}")
                if not removed:
                    return True, "No private route table or router security group found — nothing to remove."
                return True, "AWS " + "; ".join(removed) + "."

            if not rt_id:
                return False, "Could not find private route table (intelliconops-private-rt)."
            if not sg_id:
                return False, f"Could not find the managed router security group ({router_sg_name})."
            eni_id, error = lookup(
                env, "router ENI lookup", "describe-instances",
                "--filters", f"Name=tag:Name,Values={router_name}",
                "Name=tag:ManagedBy,Values=IntelliconOps",
                "Name=instance-state-name,Values=running", *vpc_filter,
                "--query", "Reservations[0].Instances[0].NetworkInterfaces[0].NetworkInterfaceId",
            )
            if error:
                return error
            if not eni_id:
                return False, "Could not find a running managed router instance ENI in the configured VPC."

            authorized = aws(
                env, "ec2", "authorize-security-group-ingress", "--group-id", sg_id,
                "--ip-permissions", forwarding_rule("IntelliconOps workload NAT"),
            )
            rule_added = authorized.returncode == 0
            if not rule_added and "InvalidPermission.Duplicate" not in (authorized.stderr or ""):
                return failure("router security-group rule", authorized)

            created = aws(
                env, "ec2", "create-route", "--route-table-id", rt_id,
                "--destination-cidr-block", "0.0.0.0/0", "--network-interface-id", eni_id,
            )
            if created.returncode != 0:
                replaced = aws(
                    env, "ec2", "replace-route", "--route-table-id", rt_id,
                    "--destination-cidr-block", "0.0.0.0/0", "--network-interface-id", eni_id,
                )
                if replaced.returncode != 0:
                    if rule_added:
                        aws(
                            env, "ec2", "revoke-security-group-ingress", "--group-id", sg_id,
                            "--ip-permissions", forwarding_rule(),
                        )
                    return failure("default route update", replaced)
            return True, (
                f"AWS route 0.0.0.0/0 → ENI {eni_id} is active in {rt_id}; "
                f"router security group {sg_id} admits {workload_subnet}."
            )
    except Exception as exc:
        return False, f"AWS route update failed: {exc}"


def _apply_gcp_nat_route(enabled: bool, config: dict) -> tuple[bool, str]:
    """Add or remove a 0.0.0.0/0 route pointing to the router instance in GCP."""
    router_name = config.get("router_vm_name", "intelliconops-wg-router")
    region = config.get("gcp_region", "europe-west2")
    zone = f"{region}-a"

    try:
        if enabled:
            # Add a route in the VPC network sending all traffic via the router instance
            subprocess.run(
                f"gcloud compute routes create intelliconops-nat-default-route "
                f"--network=intelliconops-vpc --destination-range=0.0.0.0/0 "
                f"--next-hop-instance={router_name} --next-hop-instance-zone={zone} "
                f"--priority=900 --quiet",
                shell=True, capture_output=True, text=True, timeout=30,
            )
            # Ensure the router instance can forward (enable IP forwarding)
            subprocess.run(
                f"gcloud compute instances add-tags {router_name} --zone={zone} "
                f"--tags=wg-nat-router --quiet",
                shell=True, capture_output=True, text=True, timeout=30,
            )
            return True, f"GCP route 0.0.0.0/0 → {router_name} created."
        else:
            subprocess.run(
                f"gcloud compute routes delete intelliconops-nat-default-route --quiet",
                shell=True, capture_output=True, text=True, timeout=30,
            )
            return True, "GCP NAT route deleted."
    except Exception as exc:
        return False, f"GCP route update failed: {exc}"


@app.post(
    "/v1/connectivity/workload-nat",
    response_model=WorkloadNatResponse,
    dependencies=[Depends(require_token), Depends(require_execution_grant)],
)
def workload_nat_toggle(request: WorkloadNatRequest) -> WorkloadNatResponse:
    """Enable or disable outbound internet access for workload VMs by
    configuring the WireGuard router as a NAT gateway.

    When enabled:
      - Adds iptables MASQUERADE for the workload subnet on the router.
      - Updates cloud route tables so workload VMs default-route through
        the router (Azure UDR, AWS private route table, GCP route).
      - On AWS, lets the router security group accept the workload subnet.

    When disabled, reverses these changes.
    """
    router_ip = request.router_tunnel_ip
    user = request.router_ssh_user
    workload_subnet = request.workload_subnet
    provider = request.provider
    cloud_cfg = request.cloud_config
    ssh_key = request.ssh_key_path  # may be None → uses default automation key

    cache_key = _nat_cache_key(router_ip, workload_subnet)

    try:
        if request.enabled:
            # 1. Add iptables MASQUERADE on the router
            script = (
                "UPLINK=$(ip -o -4 route show default | awk '{print $5; exit}'); "
                "test -n \"$UPLINK\" || { echo 'Router uplink was not found.' >&2; exit 1; }; "
                f"if iptables -t nat -C POSTROUTING -s {workload_subnet} -o \"$UPLINK\" -j MASQUERADE 2>/dev/null; "
                "then echo NAT_ALREADY_ACTIVE; "
                f"else iptables -t nat -A POSTROUTING -s {workload_subnet} -o \"$UPLINK\" -j MASQUERADE && echo NAT_ADDED; fi; "
                f"iptables -C FORWARD -s {workload_subnet} -j ACCEPT 2>/dev/null || iptables -A FORWARD -s {workload_subnet} -j ACCEPT; "
                f"iptables -C FORWARD -d {workload_subnet} -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT 2>/dev/null || "
                f"iptables -A FORWARD -d {workload_subnet} -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT"
            )
            result = _ssh_router(router_ip, user, script, key_path=ssh_key)
            nat_output = result.stdout or ""
            if result.returncode != 0 or not any(marker in nat_output for marker in ("NAT_ADDED", "NAT_ALREADY_ACTIVE")):
                return WorkloadNatResponse(
                    success=False, enabled=None,
                    message=f"Failed to add iptables rules on router: {result.stderr or result.stdout}",
                )

            # 2. Update cloud route tables
            route_ok, route_msg = _apply_cloud_nat_route(provider, True, cloud_cfg, request.credentials, workload_subnet)
            if not route_ok:
                # Roll back only a rule added by this request. A pre-existing
                # rule may be owned by the provisioned wg-quick configuration.
                if "NAT_ADDED" in nat_output:
                    rollback = (
                        "UPLINK=$(ip -o -4 route show default | awk '{print $5; exit}'); "
                        f"iptables -t nat -D POSTROUTING -s {workload_subnet} -o \"$UPLINK\" -j MASQUERADE 2>/dev/null; "
                        "echo ROLLED_BACK"
                    )
                    _ssh_router(router_ip, user, rollback, key_path=ssh_key)
                return WorkloadNatResponse(
                    success=False, enabled=None,
                    message=f"iptables applied but cloud route update failed: {route_msg}",
                )

            _nat_state_cache[cache_key] = (time.time(), True)
            return WorkloadNatResponse(
                success=True, enabled=True,
                message=f"Workload NAT enabled. VMs in {workload_subnet} can now reach the internet via the WireGuard router.",
                details={"router_iptables": "configured", "cloud_route": route_msg},
            )
        else:
            # Disable
            errors = []

            # 1. Remove cloud routes first (safest order)
            route_ok, route_msg = _apply_cloud_nat_route(provider, False, cloud_cfg, request.credentials, workload_subnet)
            if not route_ok:
                errors.append(f"Cloud route: {route_msg}")

            # 2. Remove iptables rules
            script = (
                "UPLINK=$(ip -o -4 route show default | awk '{print $5; exit}'); "
                f"iptables -t nat -D POSTROUTING -s {workload_subnet} -o \"$UPLINK\" -j MASQUERADE 2>/dev/null; "
                f"iptables -D FORWARD -s {workload_subnet} -j ACCEPT 2>/dev/null; "
                f"iptables -D FORWARD -d {workload_subnet} -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT 2>/dev/null; "
                f"echo NAT_DISABLED"
            )
            _ssh_router(router_ip, user, script, key_path=ssh_key)

            _nat_state_cache[cache_key] = (time.time(), False)

            if errors:
                return WorkloadNatResponse(
                    success=False, enabled=None,
                    message="Partial teardown: " + "; ".join(errors),
                    details={"errors": errors},
                )

            return WorkloadNatResponse(
                success=True, enabled=False,
                message="Workload NAT disabled. Workload VMs are isolated from the internet again.",
                details={"router_iptables": "removed", "cloud_route": route_msg},
            )
    except Exception as exc:
        logger.exception("Workload NAT toggle failed for %s", router_ip)
        return WorkloadNatResponse(
            success=False, enabled=None,
            message=f"NAT toggle failed: {exc}",
        )


def _apply_cloud_nat_route(
    provider: str, enabled: bool, config: dict, credentials=None, workload_subnet: str = "",
) -> tuple[bool, str]:
    if provider == "azure":
        return _apply_azure_nat_route(enabled, config)
    elif provider == "aws":
        return _apply_aws_nat_route(enabled, config, credentials, workload_subnet)
    elif provider == "gcp":
        return _apply_gcp_nat_route(enabled, config)
    return False, f"Unknown provider: {provider}"


@app.get(
    "/v1/connectivity/workload-nat/status",
    response_model=WorkloadNatResponse,
    dependencies=[Depends(require_token)],
)
def workload_nat_status(
    router_tunnel_ip: str = Query(..., description="Router tunnel IP"),
    ssh_user: str = Query("intelliconops"),
    workload_subnet: str = Query(..., description="Workload subnet CIDR", pattern=r"^(?:\d{1,3}\.){3}\d{1,3}/\d{1,2}$"),
    ssh_key_path: str | None = Query(None, description="Optional SSH private key path"),
) -> WorkloadNatResponse:
    """Check whether workload NAT is currently active on the router."""
    cache_key = _nat_cache_key(router_tunnel_ip, workload_subnet)
    cached = _nat_state_cache.get(cache_key)
    if cached and (time.time() - cached[0]) < 60:
        return WorkloadNatResponse(
            success=True, enabled=cached[1],
            message=f"Workload NAT is {'active' if cached[1] else 'inactive'} (cached).",
        )

    try:
        active = _check_nat_iptables(router_tunnel_ip, ssh_user, workload_subnet, key_path=ssh_key_path)
        _nat_state_cache[cache_key] = (time.time(), active)
        return WorkloadNatResponse(
            success=True, enabled=active,
            message=f"Workload NAT is {'active' if active else 'inactive'}.",
        )
    except Exception as exc:
        return WorkloadNatResponse(
            success=False, enabled=None,
            message=f"Could not check NAT status: {exc}",
        )


# ── WebSocket SSH console ──────────────────────────────────────────────────
SSH_USER = os.getenv("ANSIBLE_REMOTE_USER", "intelliconops")


@app.websocket("/v1/console/ws")
async def console_ws(
    websocket: WebSocket,
    host: str,
    provider: str = "aws",
    rows: int = DEFAULT_ROWS,
    cols: int = DEFAULT_COLS,
):
    await websocket.accept()
    key = os.getenv("INTELLICONOPS_GOVERNANCE_SIGNING_KEY", "")
    if len(key) < 32 or hmac.compare_digest(key, os.getenv("INTELLICONOPS_WORKER_TOKEN", "")):
        await websocket.close(code=4403, reason="Console grant signing is unavailable")
        return
    try:
        auth = await asyncio.wait_for(websocket.receive_json(), timeout=10)
        token = auth["grant"] if isinstance(auth, dict) and auth.get("type") == "auth" else None
        if not isinstance(token, str):
            raise ValueError("Console grant is required")
        claims = verify_grant(
            token,
            key,
            "/v1/console/ws",
            f"{host}\n{provider}".encode(),
        )
        await run_in_threadpool(consume_grant, token, claims["jti"])
    except Exception:
        await websocket.close(code=4403, reason="Invalid, expired or reused console grant")
        return

    ssh_user = "ubuntu" if provider == "aws" else SSH_USER
    ssh_key = "/workspace/aws/intelliconops-key.pem" if provider == "aws" else SSH_KEY_PATH
    ssh_cmd = build_ssh_command(ssh_user, host, ssh_key)
    session = None
    try:
        session = await PtyProcess.spawn(
            ssh_cmd,
            dimensions=terminal_dimensions(rows, cols),
            environment=terminal_environment(),
        )

        async def ws_to_ssh():
            while True:
                message = await websocket.receive()
                if message["type"] == "websocket.disconnect":
                    return
                event = parse_client_event(text=message.get("text"), data=message.get("bytes"))
                if event is None:
                    continue
                if event.kind == "resize" and event.dimensions is not None:
                    session.resize(event.dimensions)
                elif event.kind == "input":
                    await session.write(event.data)

        async def ssh_to_ws():
            while True:
                data = await session.read(4096)
                if not data:
                    return
                await websocket.send_bytes(data)

        tasks = {asyncio.create_task(ws_to_ssh()), asyncio.create_task(ssh_to_ws())}
        done, pending = await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
        for task in pending:
            task.cancel()
        await asyncio.gather(*done, return_exceptions=True)
        await asyncio.gather(*pending, return_exceptions=True)

    except Exception as e:
        try:
            await websocket.send_text(f"Connection error: {e}\r\n")
        except Exception:
            pass
    finally:
        if session:
            await session.close()
        try:
            await websocket.close()
        except Exception:
            pass
