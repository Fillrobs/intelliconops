from __future__ import annotations

import hashlib
import json
import os
import re
from collections.abc import Callable, Mapping
from dataclasses import dataclass
from pathlib import Path
from typing import Any

from intelliconops_worker.iac.artifact_store import ArtifactStore
from intelliconops_worker.iac.command_runner import CommandResult, CommandRunner, CommandRunnerError
from intelliconops_worker.iac.credential_adapter import CloudCredentialAdapter
from intelliconops_worker.iac.plan_parser import PlanParser, PlanParserError
from intelliconops_worker.iac.state_parser import StateParser, StateParserError
from intelliconops_worker.iac.workspace_manager import IacWorkspace, WorkspaceManager


@dataclass(frozen=True)
class OpenTofuValidationResult:
    ok: bool
    init: CommandResult
    fmt: CommandResult | None = None
    validate: CommandResult | None = None
    diagnostics: tuple[dict[str, Any], ...] = ()
    error_code: str | None = None

    def as_dict(self) -> dict[str, object]:
        return {
            "ok": self.ok,
            "init": self.init.as_dict(),
            "fmt": self.fmt.as_dict() if self.fmt else None,
            "validate": self.validate.as_dict() if self.validate else None,
            "diagnostics": list(self.diagnostics),
            "error_code": self.error_code,
        }

    def public_summary(self) -> dict[str, object]:
        """Return validation metadata without command output or environment data."""
        return {
            "ok": self.ok,
            "steps": {
                "init": self._command_summary(self.init),
                "fmt": self._command_summary(self.fmt),
                "validate": self._command_summary(self.validate),
            },
            "diagnostics": list(self.diagnostics),
            "error_code": self.error_code,
        }

    @staticmethod
    def _command_summary(result: CommandResult | None) -> dict[str, object] | None:
        if result is None:
            return None
        return {
            "exit_code": result.exit_code,
            "duration_ms": result.duration_ms,
            "timed_out": result.timed_out,
            "cancelled": result.cancelled,
            "output_truncated": result.output_truncated,
        }


@dataclass(frozen=True)
class OpenTofuPlanResult:
    ok: bool
    init: CommandResult
    fmt: CommandResult | None = None
    validate: CommandResult | None = None
    plan: CommandResult | None = None
    show: CommandResult | None = None
    diagnostics: tuple[dict[str, Any], ...] = ()
    parsed_plan: dict[str, Any] | None = None
    plan_hash: str | None = None
    saved_plan_reference: str | None = None
    plan_json_reference: str | None = None
    error_code: str | None = None

    def public_summary(self) -> dict[str, object]:
        return {
            "ok": self.ok,
            "steps": {
                "init": OpenTofuValidationResult._command_summary(self.init),
                "fmt": OpenTofuValidationResult._command_summary(self.fmt),
                "validate": OpenTofuValidationResult._command_summary(self.validate),
                "plan": OpenTofuValidationResult._command_summary(self.plan),
                "show": OpenTofuValidationResult._command_summary(self.show),
            },
            "diagnostics": list(self.diagnostics),
            "plan": self.parsed_plan,
            "plan_hash": self.plan_hash,
            "saved_plan_reference": self.saved_plan_reference,
            "plan_json_reference": self.plan_json_reference,
            "error_code": self.error_code,
        }


@dataclass(frozen=True)
class OpenTofuApplyResult:
    ok: bool
    apply: CommandResult | None = None
    output: CommandResult | None = None
    show: CommandResult | None = None
    outputs: dict[str, Any] | None = None
    resources: tuple[dict[str, Any], ...] = ()
    state_reference: str | None = None
    error_code: str | None = None
    diagnostics: tuple[dict[str, Any], ...] = ()

    def public_summary(self) -> dict[str, object]:
        return {
            "ok": self.ok,
            "steps": {
                "apply": OpenTofuValidationResult._command_summary(self.apply),
                "output": OpenTofuValidationResult._command_summary(self.output),
                "show": OpenTofuValidationResult._command_summary(self.show),
            },
            "outputs": self.outputs or {},
            "resources": list(self.resources),
            "state_reference": self.state_reference,
            "error_code": self.error_code,
            "diagnostics": list(self.diagnostics),
        }


class OpenTofuExecutor:
    """Small initial OpenTofu service supporting diagnostics, init, fmt, and validate."""

    def __init__(
        self,
        *,
        workspace_manager: WorkspaceManager | None = None,
        command_runner: CommandRunner | None = None,
        credential_adapter: CloudCredentialAdapter | None = None,
        plugin_cache: Path | str | None = None,
    ) -> None:
        self.workspaces = workspace_manager or WorkspaceManager()
        self.plugin_cache = Path(
            plugin_cache or os.getenv("TF_PLUGIN_CACHE_DIR", "/var/cache/intelliconops/tofu/plugins")
        ).expanduser().resolve()
        self.plugin_cache.mkdir(parents=True, exist_ok=True, mode=0o700)
        self.plugin_cache.chmod(0o700)
        self.runner = command_runner or CommandRunner(allowed_root=self.workspaces.root)
        self.credentials = credential_adapter or CloudCredentialAdapter()

    def diagnostics(self) -> dict[str, object]:
        try:
            result = self.runner.run(
                ("version", "-json"),
                cwd=self._diagnostic_directory(),
                environment=self._base_environment(None),
                timeout_seconds=15,
            )
        except CommandRunnerError as exception:
            return {"available": False, "version": None, "error": str(exception)}

        version = None
        if result.succeeded:
            try:
                payload = json.loads(result.stdout)
                version = payload.get("terraform_version") or payload.get("opentofu_version")
            except (json.JSONDecodeError, AttributeError):
                version = result.stdout.strip().splitlines()[0] if result.stdout.strip() else None
        return {
            "available": result.succeeded,
            "version": version,
            "exit_code": result.exit_code,
            "error": result.stderr.strip() or None,
        }

    def init(
        self,
        workspace: IacWorkspace,
        *,
        environment: Mapping[str, str] | None = None,
        sensitive_values: tuple[str, ...] = (),
        backend: bool = False,
        cancelled: Callable[[], bool] | None = None,
    ) -> CommandResult:
        arguments = ["init", "-input=false", "-no-color"]
        if not backend:
            arguments.append("-backend=false")
        return self._run(
            workspace,
            tuple(arguments),
            environment=environment,
            sensitive_values=sensitive_values,
            timeout_seconds=300,
            cancelled=cancelled,
        )

    def fmt_check(
        self,
        workspace: IacWorkspace,
        *,
        environment: Mapping[str, str] | None = None,
        sensitive_values: tuple[str, ...] = (),
        cancelled: Callable[[], bool] | None = None,
    ) -> CommandResult:
        return self._run(
            workspace,
            ("fmt", "-check", "-recursive", "-no-color"),
            environment=environment,
            sensitive_values=sensitive_values,
            timeout_seconds=60,
            cancelled=cancelled,
        )

    def validate(
        self,
        workspace: IacWorkspace,
        *,
        environment: Mapping[str, str] | None = None,
        sensitive_values: tuple[str, ...] = (),
        cancelled: Callable[[], bool] | None = None,
    ) -> CommandResult:
        return self._run(
            workspace,
            ("validate", "-json"),
            environment=environment,
            sensitive_values=sensitive_values,
            timeout_seconds=120,
            cancelled=cancelled,
        )

    def validate_configuration(
        self,
        *,
        tenant_id: str,
        deployment_id: str,
        files: Mapping[str, str],
        variables: Mapping[str, object] | None = None,
        provider: str = "mock",
        credentials: Mapping[str, Any] | object | None = None,
        cancelled: Callable[[], bool] | None = None,
    ) -> OpenTofuValidationResult:
        workspace = self.workspaces.prepare(tenant_id, deployment_id)
        self.workspaces.write_configuration(workspace, files)
        self.workspaces.write_variables(workspace, variables or {})

        with self.credentials.environment_for(provider, credentials or {}) as credential_environment:
            environment = credential_environment.environment
            secrets = credential_environment.sensitive_values
            init_result = self.init(
                workspace,
                environment=environment,
                sensitive_values=secrets,
                cancelled=cancelled,
            )
            if not init_result.succeeded:
                return OpenTofuValidationResult(False, init_result, error_code=self._failure_code(init_result, "IAC_INIT_FAILED"))

            fmt_result = self.fmt_check(
                workspace,
                environment=environment,
                sensitive_values=secrets,
                cancelled=cancelled,
            )
            if not fmt_result.succeeded:
                return OpenTofuValidationResult(
                    False,
                    init_result,
                    fmt=fmt_result,
                    error_code=self._failure_code(fmt_result, "IAC_FORMAT_FAILED"),
                )

            validate_result = self.validate(
                workspace,
                environment=environment,
                sensitive_values=secrets,
                cancelled=cancelled,
            )
            diagnostics = self._validation_diagnostics(validate_result.stdout)
            return OpenTofuValidationResult(
                validate_result.succeeded,
                init_result,
                fmt_result,
                validate_result,
                diagnostics,
                None if validate_result.succeeded else self._failure_code(validate_result, "IAC_VALIDATION_FAILED"),
            )

    def plan_configuration(
        self,
        *,
        tenant_id: str,
        deployment_id: str,
        run_id: str,
        files: Mapping[str, str],
        variables: Mapping[str, object] | None = None,
        provider: str = "mock",
        credentials: Mapping[str, Any] | object | None = None,
        artifact_store: ArtifactStore | None = None,
        save_apply_artifact: bool = True,
        destroy_plan: bool = False,
        cancelled: Callable[[], bool] | None = None,
    ) -> OpenTofuPlanResult:
        workspace = self.workspaces.prepare(tenant_id, deployment_id)
        self.workspaces.write_configuration(workspace, files)
        self.workspaces.write_variables(workspace, variables or {})
        run_directory = self.workspaces.create_run_directory(workspace, run_id)
        plaintext_plan = run_directory / "tfplan"
        store = artifact_store or ArtifactStore()

        with self.credentials.environment_for(provider, credentials or {}) as credential_environment:
            environment = credential_environment.environment
            secrets = credential_environment.sensitive_values
            init_result = self.init(workspace, environment=environment, sensitive_values=secrets, cancelled=cancelled)
            if not init_result.succeeded:
                return OpenTofuPlanResult(False, init_result, error_code=self._failure_code(init_result, "IAC_INIT_FAILED"))

            fmt_result = self.fmt_check(workspace, environment=environment, sensitive_values=secrets, cancelled=cancelled)
            if not fmt_result.succeeded:
                return OpenTofuPlanResult(False, init_result, fmt=fmt_result, error_code=self._failure_code(fmt_result, "IAC_FORMAT_FAILED"))

            validate_result = self.validate(workspace, environment=environment, sensitive_values=secrets, cancelled=cancelled)
            diagnostics = self._validation_diagnostics(validate_result.stdout)
            if not validate_result.succeeded:
                return OpenTofuPlanResult(
                    False,
                    init_result,
                    fmt_result,
                    validate_result,
                    diagnostics=diagnostics,
                    error_code=self._failure_code(validate_result, "IAC_VALIDATION_FAILED"),
                )

            try:
                self._restore_state(workspace, store, tenant_id, deployment_id)
                plan_arguments = ["plan", "-input=false", "-lock-timeout=60s", "-no-color"]
                if destroy_plan:
                    plan_arguments.append("-destroy")
                plan_arguments.append(f"-out={plaintext_plan}")
                plan_result = self._run(
                    workspace,
                    tuple(plan_arguments),
                    environment=environment,
                    sensitive_values=secrets,
                    timeout_seconds=600,
                    cancelled=cancelled,
                )
                if not plan_result.succeeded:
                    return OpenTofuPlanResult(
                        False,
                        init_result,
                        fmt_result,
                        validate_result,
                        plan_result,
                        diagnostics=self._failure_diagnostics(plan_result, "OpenTofu plan failed") + diagnostics,
                        error_code=self._failure_code(plan_result, "IAC_PLAN_FAILED"),
                    )

                show_result = self._run(
                    workspace,
                    ("show", "-json", str(plaintext_plan)),
                    environment=environment,
                    sensitive_values=secrets,
                    timeout_seconds=180,
                    cancelled=cancelled,
                )
                if not show_result.succeeded or show_result.output_truncated:
                    return OpenTofuPlanResult(
                        False,
                        init_result,
                        fmt_result,
                        validate_result,
                        plan_result,
                        show_result,
                        diagnostics=diagnostics,
                        error_code=self._failure_code(show_result, "IAC_PLAN_JSON_FAILED"),
                    )

                raw_json = show_result.stdout.encode("utf-8")
                parsed_json = json.loads(show_result.stdout)
                parsed_plan = PlanParser().parse(parsed_json)
                reference_root = f"iac-artifact://{tenant_id}/{deployment_id}/runs/{run_id}"
                raw_plan = plaintext_plan.read_bytes() if save_apply_artifact else None
                saved_reference = (
                    store.encrypt(raw_plan, run_directory / "tfplan.enc", f"{reference_root}/tfplan.enc")
                    if raw_plan is not None else None
                )
                json_reference = store.encrypt(raw_json, run_directory / "plan.json.enc", f"{reference_root}/plan.json.enc")
                return OpenTofuPlanResult(
                    True,
                    init_result,
                    fmt_result,
                    validate_result,
                    plan_result,
                    show_result,
                    diagnostics,
                    parsed_plan,
                    hashlib.sha256(raw_plan).hexdigest() if raw_plan is not None else None,
                    saved_reference,
                    json_reference,
                )
            except (json.JSONDecodeError, OSError, PlanParserError, ValueError):
                return OpenTofuPlanResult(
                    False,
                    init_result,
                    fmt_result,
                    validate_result,
                    locals().get("plan_result"),
                    locals().get("show_result"),
                    diagnostics=diagnostics,
                    error_code="IAC_PLAN_ARTIFACT_FAILED",
                )
            finally:
                plaintext_plan.unlink(missing_ok=True)
                self._persist_state(workspace, store, tenant_id, deployment_id)

    def apply_saved_plan(
        self,
        *,
        tenant_id: str,
        deployment_id: str,
        plan_run_id: str,
        apply_run_id: str,
        files: Mapping[str, str],
        expected_plan_hash: str,
        saved_plan_reference: str,
        variables: Mapping[str, object] | None = None,
        provider: str = "mock",
        credentials: Mapping[str, Any] | object | None = None,
        artifact_store: ArtifactStore | None = None,
        cancelled: Callable[[], bool] | None = None,
    ) -> OpenTofuApplyResult:
        workspace = self.workspaces.prepare(tenant_id, deployment_id)
        self.workspaces.write_configuration(workspace, files)
        self.workspaces.write_variables(workspace, variables or {})
        plan_directory = self.workspaces.existing_run_directory(workspace, plan_run_id)
        apply_directory = self.workspaces.create_run_directory(workspace, apply_run_id)
        plaintext_plan = apply_directory / "approved.tfplan"
        store = artifact_store or ArtifactStore()
        expected_reference = (
            f"iac-artifact://{tenant_id}/{deployment_id}/runs/{plan_run_id}/tfplan.enc"
        )
        if saved_plan_reference != expected_reference:
            return OpenTofuApplyResult(False, error_code="IAC_PLAN_REFERENCE_INVALID")

        try:
            raw_plan = store.decrypt(plan_directory / "tfplan.enc", saved_plan_reference)
            if hashlib.sha256(raw_plan).hexdigest() != expected_plan_hash:
                return OpenTofuApplyResult(False, error_code="IAC_PLAN_HASH_MISMATCH")
            plaintext_plan.write_bytes(raw_plan)
            plaintext_plan.chmod(0o600)
            self._restore_state(workspace, store, tenant_id, deployment_id)

            with self.credentials.environment_for(provider, credentials or {}) as credential_environment:
                environment = credential_environment.environment
                secrets = credential_environment.sensitive_values
                apply_result = self._run(
                    workspace,
                    ("apply", "-input=false", "-no-color", str(plaintext_plan)),
                    environment=environment,
                    sensitive_values=secrets,
                    timeout_seconds=840,
                    cancelled=cancelled,
                )
                if not apply_result.succeeded:
                    return OpenTofuApplyResult(
                        False,
                        apply=apply_result,
                        error_code=self._failure_code(apply_result, "IAC_APPLY_FAILED"),
                        diagnostics=self._failure_diagnostics(apply_result, "OpenTofu apply failed"),
                    )

                output_result = self._run(
                    workspace,
                    ("output", "-json"),
                    environment=environment,
                    sensitive_values=secrets,
                    timeout_seconds=120,
                    cancelled=cancelled,
                )
                show_result = self._run(
                    workspace,
                    ("show", "-json"),
                    environment=environment,
                    sensitive_values=secrets,
                    timeout_seconds=180,
                    cancelled=cancelled,
                )
                if not output_result.succeeded or not show_result.succeeded or show_result.output_truncated:
                    failed = output_result if not output_result.succeeded else show_result
                    return OpenTofuApplyResult(
                        False,
                        apply=apply_result,
                        output=output_result,
                        show=show_result,
                        error_code=self._failure_code(failed, "IAC_POST_APPLY_FAILED"),
                        diagnostics=self._failure_diagnostics(failed, "OpenTofu state synchronisation failed"),
                    )

                parser = StateParser()
                outputs = parser.parse_outputs(json.loads(output_result.stdout))
                resources = tuple(parser.parse_resources(json.loads(show_result.stdout), provider))
                self._persist_state(workspace, store, tenant_id, deployment_id)
                state_reference = (
                    self._state_reference(tenant_id, deployment_id)
                    if (workspace.state / "terraform.tfstate.enc").exists()
                    else None
                )
                return OpenTofuApplyResult(
                    True,
                    apply_result,
                    output_result,
                    show_result,
                    outputs,
                    resources,
                    state_reference,
                )
        except (json.JSONDecodeError, OSError, StateParserError, ValueError):
            return OpenTofuApplyResult(False, error_code="IAC_APPLY_ARTIFACT_FAILED")
        finally:
            plaintext_plan.unlink(missing_ok=True)
            self._persist_state(workspace, store, tenant_id, deployment_id)

    def _run(
        self,
        workspace: IacWorkspace,
        arguments: tuple[str, ...],
        *,
        environment: Mapping[str, str] | None,
        sensitive_values: tuple[str, ...],
        timeout_seconds: int,
        cancelled: Callable[[], bool] | None,
    ) -> CommandResult:
        return self.runner.run(
            arguments,
            cwd=workspace.config,
            environment=self._base_environment(workspace) | dict(environment or {}),
            sensitive_values=sensitive_values,
            timeout_seconds=timeout_seconds,
            cancelled=cancelled,
        )

    def _failure_diagnostics(
        self,
        result: CommandResult,
        summary: str,
    ) -> tuple[dict[str, Any], ...]:
        if result.timed_out:
            detail = "The OpenTofu operation exceeded its execution timeout."
        elif result.cancelled:
            detail = "The OpenTofu operation was cancelled."
        else:
            detail = result.stderr.strip() or "OpenTofu exited without returning an error description."

        # CommandRunner has already replaced exact credential values. This second
        # pass protects against providers echoing common secret assignments in a
        # diagnostic and avoids exposing the private workspace path.
        detail = re.sub(
            r"(?i)\b(client_secret|password|access_token|refresh_token|private_key|secret)\b(\s*[:=]\s*)(\"[^\"]*\"|'[^']*'|\S+)",
            r"\1\2[REDACTED]",
            detail,
        )
        detail = detail.replace(str(self.workspaces.root), "[iac-workspace]")
        detail = detail[:4000]

        return ({"severity": "error", "summary": summary, "detail": detail},)

    def _base_environment(self, workspace: IacWorkspace | None) -> dict[str, str]:
        environment = {
            "TF_IN_AUTOMATION": "1",
            "TF_INPUT": "0",
            "TF_PLUGIN_CACHE_DIR": str(self.plugin_cache),
        }
        if workspace:
            data_directory = workspace.artifacts / "tofu-data"
            data_directory.mkdir(mode=0o700, exist_ok=True)
            environment["TF_DATA_DIR"] = str(data_directory)
        return environment

    def _diagnostic_directory(self) -> Path:
        self.workspaces.root.mkdir(parents=True, exist_ok=True, mode=0o700)
        return self.workspaces.root

    @staticmethod
    def _state_reference(tenant_id: str, deployment_id: str, backup: bool = False) -> str:
        name = "terraform.tfstate.backup.enc" if backup else "terraform.tfstate.enc"
        return f"iac-artifact://{tenant_id}/{deployment_id}/state/{name}"

    def _restore_state(
        self,
        workspace: IacWorkspace,
        store: ArtifactStore,
        tenant_id: str,
        deployment_id: str,
    ) -> None:
        encrypted = workspace.state / "terraform.tfstate.enc"
        plaintext = workspace.config / "terraform.tfstate"
        plaintext.unlink(missing_ok=True)
        if encrypted.exists():
            plaintext.write_bytes(
                store.decrypt(encrypted, self._state_reference(tenant_id, deployment_id))
            )
            plaintext.chmod(0o600)

    def _persist_state(
        self,
        workspace: IacWorkspace,
        store: ArtifactStore,
        tenant_id: str,
        deployment_id: str,
    ) -> None:
        for source_name, destination_name, backup in (
            ("terraform.tfstate", "terraform.tfstate.enc", False),
            ("terraform.tfstate.backup", "terraform.tfstate.backup.enc", True),
        ):
            plaintext = workspace.config / source_name
            if not plaintext.exists():
                continue
            store.encrypt(
                plaintext.read_bytes(),
                workspace.state / destination_name,
                self._state_reference(tenant_id, deployment_id, backup),
            )
            plaintext.unlink(missing_ok=True)

    @staticmethod
    def _validation_diagnostics(output: str) -> tuple[dict[str, Any], ...]:
        try:
            payload = json.loads(output)
        except json.JSONDecodeError:
            return ()
        diagnostics = payload.get("diagnostics", []) if isinstance(payload, dict) else []
        return tuple(item for item in diagnostics if isinstance(item, dict))

    @staticmethod
    def _failure_code(result: CommandResult, default: str) -> str:
        if result.cancelled:
            return "IAC_CANCELLED"
        if result.timed_out:
            return "IAC_TIMEOUT"
        return default
