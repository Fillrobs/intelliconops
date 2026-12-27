import asyncio
import base64
import hashlib
import hmac
import json
import time
from unittest.mock import Mock

import pytest
from fastapi import HTTPException
from starlette.requests import Request

from intelliconops_worker.execution_grants import GRANT_HEADER, require_execution_grant, verify_grant
from intelliconops_worker.main import app


KEY = "independent-test-signing-key-abcdefghijklmnopqrstuvwxyz"
ENDPOINT = "/governed/v1/automation/execute"


def encode(data):
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode()


def sign(claims):
    encoded = encode(json.dumps(claims, separators=(",", ":")).encode())
    return encoded + "." + encode(hmac.new(KEY.encode(), encoded.encode(), hashlib.sha256).digest())


def fixture():
    body = json.dumps({"job_id": 1, "provider": "mock", "host": "192.0.2.10", "vm_name": "target", "resource_group": "rg", "step": {"key": "health", "type": "health_check"}}).encode()
    now = int(time.time())
    claims = {
        "v": 1, "aud": "intelliconops-worker", "jti": "f4ddb707-01ae-42b1-a2ba-1a2dfd27e29c",
        "iat": now, "exp": now + 60, "endpoint": ENDPOINT, "body_sha256": hashlib.sha256(body).hexdigest(),
        "subject": {"authority": "blueprint", "job_id": 1, "blueprint_version_id": 2, "review_id": 3,
                    "release_id": 4, "operator_id": 5, "target_vm_id": 6, "group_id": 7, "cloud_account_id": 8,
                    "bundle_checksum": "a" * 64, "request_checksum": "b" * 64, "provider": "mock", "target_host": "192.0.2.10",
                    "vm_name": "target", "resource_group": "rg", "step_key": "health", "step_type": "health_check"},
    }
    return body, claims


def request_for(body, path, token=None):
    async def receive():
        return {"type": "http.request", "body": body, "more_body": False}

    headers = [(GRANT_HEADER.lower().encode(), token.encode())] if token else []
    return Request({"type": "http", "method": "POST", "path": path, "headers": headers, "scheme": "http", "server": ("worker", 8000)}, receive)


def test_grant_binds_raw_body_audience_endpoint_target_and_expiry():
    body, claims = fixture()
    token = sign(claims)
    assert verify_grant(token, KEY, ENDPOINT, body, claims["iat"]) == claims
    for candidate, endpoint, payload, now in [
        (token, ENDPOINT, body + b" ", claims["iat"]),
        (token, "/v1/automation/execute", body, claims["iat"]),
        (token, ENDPOINT, body, claims["exp"]),
        (token[:-2] + "xx", ENDPOINT, body, claims["iat"]),
        (sign({**claims, "aud": "other-worker"}), ENDPOINT, body, claims["iat"]),
        (sign({**claims, "exp": claims["iat"] + 600}), ENDPOINT, body, claims["iat"]),
    ]:
        with pytest.raises(HTTPException) as error:
            verify_grant(candidate, KEY, endpoint, payload, now)
        assert error.value.status_code == 403
    wrong_target = {**claims, "subject": {**claims["subject"], "target_host": "192.0.2.99"}}
    with pytest.raises(HTTPException):
        verify_grant(sign(wrong_target), KEY, ENDPOINT, body, claims["iat"])


def test_worker_entry_requires_and_consumes_grant_before_execution(monkeypatch):
    body, claims = fixture()
    monkeypatch.setenv("INTELLICONOPS_GOVERNANCE_SIGNING_KEY", KEY)
    monkeypatch.setenv("INTELLICONOPS_WORKER_TOKEN", "separate-worker-token")
    monkeypatch.setenv("INTELLICONOPS_GOVERNANCE_CONSUME_URL", "http://control/api/internal/worker-grants/consume")
    response = Mock(status_code=200)
    response.json.return_value = {"grant_id": claims["jti"], "consumed": True}
    post = Mock(return_value=response)
    monkeypatch.setattr("intelliconops_worker.execution_grants.requests.post", post)
    for path in (ENDPOINT, "/v1/automation/execute"):
        with pytest.raises(HTTPException) as error:
            asyncio.run(require_execution_grant(request_for(body, path)))
        assert error.value.status_code == 403
    post.assert_not_called()
    token = sign(claims)
    asyncio.run(require_execution_grant(request_for(body, ENDPOINT, token)))
    assert post.call_args.kwargs["headers"][GRANT_HEADER] == token
    response.status_code = 409
    with pytest.raises(HTTPException) as error:
        asyncio.run(require_execution_grant(request_for(body, ENDPOINT, token)))
    assert error.value.status_code == 409


def test_strict_mode_blocks_legacy_authority_and_governed_routes_fail_closed_without_key(monkeypatch):
    body, claims = fixture()
    monkeypatch.delenv("INTELLICONOPS_GOVERNANCE_SIGNING_KEY", raising=False)
    monkeypatch.setenv("INTELLICONOPS_REQUIRE_BLUEPRINT_APPROVAL", "false")
    with pytest.raises(HTTPException) as error:
        asyncio.run(require_execution_grant(request_for(body, ENDPOINT)))
    assert error.value.status_code == 503
    monkeypatch.setenv("INTELLICONOPS_GOVERNANCE_SIGNING_KEY", KEY)
    monkeypatch.setenv("INTELLICONOPS_REQUIRE_BLUEPRINT_APPROVAL", "true")
    path = "/v1/automation/execute"
    legacy = {**claims, "endpoint": path, "subject": {"authority": "legacy_blueprint"}}
    with pytest.raises(HTTPException) as error:
        asyncio.run(require_execution_grant(request_for(body, path, sign(legacy))))
    assert error.value.status_code == 409


def test_all_covered_http_routes_have_grant_dependency():
    endpoints = {
        "/v1/jobs/execute", "/v1/automation/execute", "/v1/iac/plan", "/v1/iac/apply",
        "/v1/iac/destroy-plan", "/v1/iac/destroy", "/v1/automation/ssh-key",
        "/v1/automation/jobs/{job_id}/cancel", "/v1/vms/run-command",
        "/v1/capabilities/cleanup-orphan", "/v1/cli/execute", "/v1/wireguard/up",
        "/v1/wireguard/down", "/v1/connectivity/workload-nat",
    }
    governed = {
        "/v1/jobs/execute", "/v1/automation/execute", "/v1/iac/plan", "/v1/iac/apply",
        "/v1/iac/destroy-plan", "/v1/iac/destroy",
    }
    expected = endpoints | {"/governed" + endpoint for endpoint in governed}
    protected = {route.path for route in app.routes if hasattr(route, "dependant") and any(dependency.call is require_execution_grant for dependency in route.dependant.dependencies)}
    assert expected <= protected


def test_governed_iac_grant_requires_the_reviewed_module_source_checksum():
    _, claims = fixture()
    endpoint = "/governed/v1/iac/plan"
    payload = {"provider": "mock", "deployment_id": "deployment", "module_key": "aws/linux_vm", "module_version": "1.0.0", "run_id": "run", "module_source_checksum": "c" * 64}
    body = json.dumps(payload).encode()
    claims.update(endpoint=endpoint, body_sha256=hashlib.sha256(body).hexdigest())
    claims["subject"].update(deployment_key="deployment", module_key="aws/linux_vm", module_version="1.0.0", iac_run_id="run", module_source_checksum="c" * 64)
    assert verify_grant(sign(claims), KEY, endpoint, body, claims["iat"]) == claims
    for checksum in (None, "d" * 64):
        claims["subject"]["module_source_checksum"] = checksum
        with pytest.raises(HTTPException) as error:
            verify_grant(sign(claims), KEY, endpoint, body, claims["iat"])
        assert error.value.status_code == 403


def test_console_grant_binds_the_exact_host_and_provider():
    endpoint = "/v1/console/ws"
    body = b"192.0.2.50\naws"
    now = int(time.time())
    claims = {
        "v": 1, "aud": "intelliconops-worker", "jti": "f0f4d8aa-01ae-42b1-a2ba-1a2dfd27e29d",
        "iat": now, "exp": now + 60, "endpoint": endpoint,
        "body_sha256": hashlib.sha256(body).hexdigest(),
        "subject": {"authority": "standalone", "job_id": None, "step_id": None, "iac_run_id": None},
    }
    token = sign(claims)
    assert verify_grant(token, KEY, endpoint, body, now) == claims
    with pytest.raises(HTTPException) as error:
        verify_grant(token, KEY, endpoint, b"192.0.2.99\naws", now)
    assert error.value.status_code == 403
