"""Validate and consume control-plane execution authority before worker mutation."""

import base64
import hashlib
import hmac
import json
import os
import time

import requests
from fastapi import HTTPException, Request
from starlette.concurrency import run_in_threadpool


GRANT_HEADER = "X-IntelliconOps-Execution-Grant"
MAX_TTL_SECONDS = 60


def _base64url(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode("ascii")


def verify_grant(token: str, key: str, endpoint: str, body: bytes, now: int | None = None) -> dict:
    """Verify the signature, audience, short lifetime, endpoint and raw body digest."""
    now = int(time.time()) if now is None else now
    try:
        if len(token) > 8192:
            raise ValueError("Grant is too large")
        encoded, signature = token.split(".")
        expected = _base64url(hmac.new(key.encode(), encoded.encode("ascii"), hashlib.sha256).digest())
        if not hmac.compare_digest(expected, signature):
            raise ValueError("Invalid signature")
        claims = json.loads(base64.urlsafe_b64decode(encoded + "=" * (-len(encoded) % 4)))
        subject = claims["subject"]
        if (
            claims["v"] != 1 or claims["aud"] != "intelliconops-worker"
            or claims["endpoint"] != endpoint
            or not isinstance(claims["jti"], str)
            or type(claims["iat"]) is not int or type(claims["exp"]) is not int
            or claims["iat"] > now + 5 or claims["exp"] <= now
            or not 0 < claims["exp"] - claims["iat"] <= MAX_TTL_SECONDS
            or not hmac.compare_digest(claims["body_sha256"], hashlib.sha256(body).hexdigest())
            or subject["authority"] not in {"blueprint", "legacy_blueprint", "standalone"}
            or endpoint.startswith("/governed/") != (subject["authority"] == "blueprint")
        ):
            raise ValueError("Grant does not match request")
        if subject["authority"] == "blueprint":
            _verify_blueprint_subject(subject, endpoint, json.loads(body))
        return claims
    except (ValueError, TypeError, KeyError, UnicodeError) as exc:
        raise HTTPException(status_code=403, detail="Invalid, expired or mismatched worker execution grant") from exc


def _verify_blueprint_subject(subject: dict, endpoint: str, payload: dict) -> None:
    for field in ("blueprint_version_id", "release_id", "review_id", "operator_id", "target_vm_id", "group_id", "cloud_account_id", "job_id"):
        if type(subject[field]) is not int or subject[field] <= 0:
            raise ValueError("Invalid Blueprint identity")
    for field in ("bundle_checksum", "request_checksum"):
        if len(subject[field]) != 64 or any(char not in "0123456789abcdef" for char in subject[field]):
            raise ValueError("Invalid Blueprint digest")
    if payload.get("provider") != subject["provider"]:
        raise ValueError("Provider mismatch")
    if endpoint.endswith("/jobs/execute"):
        vm = payload["vm"]
        if payload["job_id"] != subject["job_id"] or payload["action"] != subject["action"]:
            raise ValueError("Job mismatch")
        if (vm["name"], vm.get("external_id"), vm["region"], vm["resource_group"]) != (
            subject["vm_name"], subject["external_id"], subject["region"], subject["resource_group"]
        ):
            raise ValueError("Target mismatch")
    elif endpoint.endswith("/automation/execute"):
        if (payload["job_id"], payload["host"], payload.get("vm_name"), payload.get("resource_group")) != (
            subject["job_id"], subject["target_host"], subject["vm_name"], subject["resource_group"]
        ):
            raise ValueError("Automation target mismatch")
        if (payload["step"]["key"], payload["step"]["type"]) != (subject["step_key"], subject["step_type"]):
            raise ValueError("Automation step mismatch")
    elif "/iac/" in endpoint:
        if (payload["deployment_id"], payload["module_key"], payload["module_version"]) != (
            subject["deployment_key"], subject["module_key"], subject["module_version"]
        ):
            raise ValueError("Deployment mismatch")
        checksum = subject.get("module_source_checksum")
        if not isinstance(checksum, str) or len(checksum) != 64 or any(char not in "0123456789abcdef" for char in checksum) or payload.get("module_source_checksum") != checksum:
            raise ValueError("Reviewed module source mismatch")
        if endpoint.endswith(("/apply", "/destroy")):
            if (payload["apply_run_id"], payload["plan_run_id"], payload["expected_plan_hash"]) != (
                subject["iac_run_id"], subject["source_plan_id"], subject["plan_hash"]
            ):
                raise ValueError("Saved plan mismatch")
        elif payload["run_id"] != subject["iac_run_id"]:
            raise ValueError("Plan run mismatch")


def consume_grant(token: str, grant_id: str) -> None:
    """Claim once in the durable application database and recheck live authority."""
    url = os.getenv("INTELLICONOPS_GOVERNANCE_CONSUME_URL", "")
    worker_token = os.getenv("INTELLICONOPS_WORKER_TOKEN", "")
    if not url or not worker_token:
        raise HTTPException(status_code=503, detail="Worker grant consumption is unavailable")
    try:
        response = requests.post(
            url, headers={GRANT_HEADER: token, "Authorization": f"Bearer {worker_token}", "Accept": "application/json"},
            timeout=10, allow_redirects=False,
        )
        if response.status_code in (401, 403, 409):
            raise HTTPException(status_code=409, detail="Worker grant was rejected, revoked or already consumed")
        if response.status_code != 200 or response.json() != {"grant_id": grant_id, "consumed": True}:
            raise ValueError("Unexpected grant acknowledgement")
    except (requests.RequestException, ValueError) as exc:
        raise HTTPException(status_code=503, detail="Worker grant consumption could not be verified") from exc


async def require_execution_grant(request: Request) -> None:
    key = os.getenv("INTELLICONOPS_GOVERNANCE_SIGNING_KEY", "")
    strict = os.getenv("INTELLICONOPS_REQUIRE_BLUEPRINT_APPROVAL", "false").lower() in {"true", "1", "yes", "on"}
    endpoint = request.url.path
    token = request.headers.get(GRANT_HEADER, "")
    if not key and not strict and not endpoint.startswith("/governed/") and not token:
        return  # Explicit compatibility for installations awaiting coordinated configuration.
    if len(key) < 32 or hmac.compare_digest(key, os.getenv("INTELLICONOPS_WORKER_TOKEN", "")):
        raise HTTPException(status_code=503, detail="Worker grant signing is not configured")
    if not token:
        raise HTTPException(status_code=403, detail="Worker execution grant is required")
    claims = verify_grant(token, key, endpoint, await request.body())
    if strict and claims["subject"]["authority"] == "legacy_blueprint":
        raise HTTPException(status_code=409, detail="Independently approved Blueprint authority is required")
    await run_in_threadpool(consume_grant, token, claims["jti"])
