from __future__ import annotations

import json
import os
import tempfile
from collections.abc import Mapping
from contextlib import ExitStack
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

from intelliconops_worker.models import Credentials
from intelliconops_worker.providers.aws import aws_account_environment


@dataclass
class CredentialEnvironment:
    environment: dict[str, str]
    sensitive_values: tuple[str, ...] = ()
    temporary_files: list[Path] = field(default_factory=list)
    cleanup: ExitStack = field(default_factory=ExitStack, repr=False)

    def __enter__(self) -> CredentialEnvironment:
        return self

    def __exit__(self, *_: object) -> None:
        try:
            self.cleanup.close()
        finally:
            for path in self.temporary_files:
                path.unlink(missing_ok=True)


class CloudCredentialAdapter:
    """Translate existing IntelliconOps credential payloads into provider environment variables."""

    def environment_for(self, provider: str, credentials: Mapping[str, Any] | object) -> CredentialEnvironment:
        values = self._values(credentials)
        if provider == "azure":
            return self._azure(values)
        if provider == "aws":
            return self._aws(values)
        if provider == "gcp":
            return self._gcp(values)
        if provider == "mock":
            return CredentialEnvironment({})
        raise ValueError(f"Unsupported cloud provider: {provider}")

    @staticmethod
    def _values(credentials: Mapping[str, Any] | object) -> dict[str, Any]:
        if isinstance(credentials, Mapping):
            return dict(credentials)
        if hasattr(credentials, "model_dump"):
            return credentials.model_dump(exclude_none=True)
        raise TypeError("Credentials must be a mapping or Pydantic model.")

    @staticmethod
    def _azure(values: Mapping[str, Any]) -> CredentialEnvironment:
        mapping = {
            "tenant_id": "ARM_TENANT_ID",
            "subscription_id": "ARM_SUBSCRIPTION_ID",
            "client_id": "ARM_CLIENT_ID",
            "client_secret": "ARM_CLIENT_SECRET",
        }
        environment = {target: str(values[source]) for source, target in mapping.items() if values.get(source)}
        secrets = tuple(str(values[name]) for name in ("client_secret",) if values.get(name))
        return CredentialEnvironment(environment, secrets)

    @staticmethod
    def _aws(values: Mapping[str, Any]) -> CredentialEnvironment:
        mapping = {
            "aws_access_key_id": "AWS_ACCESS_KEY_ID",
            "aws_secret_access_key": "AWS_SECRET_ACCESS_KEY",
            "aws_session_token": "AWS_SESSION_TOKEN",
            "aws_region": "AWS_REGION",
            "aws_default_region": "AWS_REGION",
            "aws_profile": "AWS_PROFILE",
        }
        environment = {target: str(values[source]) for source, target in mapping.items() if values.get(source)}
        if "AWS_PROFILE" not in environment and "AWS_ACCESS_KEY_ID" not in environment:
            environment["AWS_PROFILE"] = str(values.get("profile") or "intelliconops")
        for name in ("AWS_CONFIG_FILE", "AWS_SHARED_CREDENTIALS_FILE"):
            if name in os.environ:
                environment[name] = os.environ[name]
        secrets = tuple(
            str(values[name])
            for name in ("aws_secret_access_key", "aws_session_token")
            if values.get(name)
        )
        credentials = CredentialEnvironment(environment, secrets)
        role_fields = ("aws_role_arn", "aws_trust_anchor_arn", "aws_profile_arn")
        if any(values.get(name) for name in role_fields):
            account_env = credentials.cleanup.enter_context(
                aws_account_environment(Credentials(**{name: values.get(name) for name in role_fields}))
            )
            for name in ("AWS_ACCESS_KEY_ID", "AWS_SECRET_ACCESS_KEY", "AWS_SESSION_TOKEN"):
                environment.pop(name, None)
            environment.update({name: account_env[name] for name in (
                "AWS_CONFIG_FILE", "AWS_SHARED_CREDENTIALS_FILE", "AWS_EC2_METADATA_DISABLED", "AWS_PAGER",
            )})
            environment["AWS_PROFILE"] = "intelliconops"
        return credentials

    @staticmethod
    def _gcp(values: Mapping[str, Any]) -> CredentialEnvironment:
        project_id = values.get("gcp_project_id")
        key_content = values.get("gcp_service_account_key")
        environment = {"GOOGLE_PROJECT": str(project_id)} if project_id else {}
        if not key_content:
            return CredentialEnvironment(environment)

        try:
            parsed = json.loads(str(key_content))
        except json.JSONDecodeError as exception:
            raise ValueError("GCP service account key is not valid JSON.") from exception
        if not isinstance(parsed, dict) or parsed.get("type") != "service_account":
            raise ValueError("GCP credential must be a service account JSON key.")

        serialized_key = json.dumps(parsed, separators=(",", ":"))
        sensitive_values = {
            str(key_content),
            serialized_key,
            *(str(parsed[name]) for name in ("private_key", "private_key_id", "client_email") if parsed.get(name)),
        }

        descriptor, filename = tempfile.mkstemp(prefix="intelliconops-gcp-", suffix=".json")
        path = Path(filename)
        try:
            with os.fdopen(descriptor, "w", encoding="utf-8") as handle:
                handle.write(serialized_key)
                handle.write("\n")
            path.chmod(0o600)
        except Exception:
            path.unlink(missing_ok=True)
            raise
        environment["GOOGLE_APPLICATION_CREDENTIALS"] = str(path)
        return CredentialEnvironment(environment, tuple(sensitive_values), [path])
